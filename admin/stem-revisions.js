(()=>{
  'use strict';
  const engine=window.VP3RevisionEngine,audio=window.VP3InspectionAudio,whole=window.VP3WholeMix;
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const studio=()=>window.StonefellowStemStudioV91;
  const uuid=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
  const amountText=(key,n)=>(n>0?'+':'')+(key==='volume'?(n/10).toFixed(1)+' dB':n+'% pan');
  const db=n=>n?Number((20*Math.log10(n/1e6)).toFixed(1))+' dBFS':'Silent';
  const label=e=>amountText(e.control,Number(e.amount))+' · '+engine.time(e.details.start)+' – '+engine.time(e.details.end);
  const piece=288000*4;
  async function fingerprint(bytes){
    let hashes='';
    for(let i=0;i<bytes.byteLength;i+=piece)hashes+=await audio.hex(bytes.slice(i,i+piece));
    return audio.hex(new TextEncoder().encode(hashes));
  }

  // No audio or note text in the outbox. Retry the receipt only, never the mixer command.
  const queue=new Map();
  let api,storageKey,serial=Promise.resolve();
  function persist(){
    try{
      if(queue.size)sessionStorage.setItem(storageKey,JSON.stringify([...queue]));
      else sessionStorage.removeItem(storageKey);
    }catch{/* The page can still retry from memory. */}
  }
  function flush(){
    serial=serial.catch(()=>{}).then(async()=>{
      for(const [key,q] of queue){
        if(q.receipt){
          await api('revision_commit',q.receipt);
          delete q.receipt;persist();
        }
        while(q.op){
          const op=q.op;
          const list=await api('revision_list',{});
          const e=list.items.flatMap(n=>n.edits).find(e=>e.edit_id===key);
          if(e&&Boolean(Number(e.undone))!==(op==='undo'))
            await api('revision_change',{edit:key,op,version:Number(e.version)});
          if(q.op===op)delete q.op;
        }
        queue.delete(key);persist();
      }
    });
    return serial;
  }
  window.addEventListener('vp3:inspection-edit',({detail:{token,action}})=>{
    if(!api||typeof token!=='string'||!token.startsWith('revision:'))return;
    const edit=token.slice(9);
    queue.set(edit,{...queue.get(edit),op:action});persist();
    void flush().catch(()=>{
      const status=document.querySelector('.sm-studio .sm-status');
      if(status)status.textContent='History pending. Retry in Revisions to sync Undo and learning.';
    });
  });

  function attach({panel,root,cfg,assets,call,run,notify,add,select,button,tick,draft,invalidate,plan,compute}){
    if(!api){
      api=call;storageKey='vp3.revisions.'+assets.revision;
      try{
        for(const [id,row] of JSON.parse(sessionStorage.getItem(storageKey)||'[]'))queue.set(id,row);
      }catch{/* Unavailable storage is not a saved receipt. */}
    }
    let list,mix,filter='open',pair=null,player,url;
    const name=id=>cfg.stems.find(s=>Number(s.id)===Number(id))?.name||'Unavailable stem';
    const rows=cfg.stems.filter(s=>Number(s.id)>0&&!s.isEmptyRecordingTrack);
    const duration=()=>Math.floor(runtime().inspectionClock().duration*1000);
    const row=p=>add(p,'div','','vi-row');
    const box=p=>add(p,'section','','sm-box');
    const note=(p,msg)=>add(p,'p',msg,'vi-note');
    const field=(p,title,value,type='text')=>{
      const input=add(add(p,'label',title),'input');input.type=type;input.value=value;input.setAttribute('aria-label',title);
      return input;
    };
    const versions=window.VP3MixVersions?.attach({panel,root,cfg,assets,call,run,notify,add,select,button,tick,invalidate,plan,
      compute,pass,load,uuid,field,box,row,note,rows,duration,header,name,fingerprint,amountText});
    function stop(){
      versions?.stop();
      for(const el of panel.querySelectorAll('audio'))el.pause();
      if(player){player.pause();player.removeAttribute('src');player.remove();player=null;}
      if(url)URL.revokeObjectURL(url);url='';
    }
    function play(host,bytes,heard){
      stop();url=URL.createObjectURL(new Blob([engine.wav(bytes)],{type:'audio/wav'}));
      player=add(host,'audio');player.src=url;player.controls=true;player.onended=heard;
      void player.play().catch(()=>notify('Press Play to hear this passage.'));
    }
    async function load(signal,selected){
      await serial.catch(()=>{});
      list=await call('revision_list',{},signal);mix=await audio.mixFingerprint();
      signal.throwIfAborted();panel.replaceChildren();root.scrollTop=0;
      if(queue.size){
        const pending=box(panel);
        add(pending,'strong','Applied locally · History pending');
        note(pending,'Reconnect and save the receipt before another edit. Retrying never repeats the change.');
        button(pending,'Retry history save',()=>run(async s=>{await flush();await load(s,selected);}));
        button(pending,'Discard pending receipt',()=>run(async s=>{
          if(!confirm('Discard unsent changes to history? Your local mix stays as edited. Check learning in My Soundbase.'))return;
          queue.clear();persist();await load(s);
        }));
      }
      if(versions&&!queue.size){
        if(draft?.versions){
          const compose=draft.compose;draft=null;await versions.open(signal,compose);return;
        }
        if(!selected)versions.entry();
      }
      const item=list.items.find(n=>n.note_id===selected);
      if(item&&!queue.size)return showNote(item);
      const compose=add(panel,'details','','sm-box');
      add(compose,'summary',draft?.body?'Confirm your draft note':'Add a note at the playhead');
      compose.open=!!draft?.body||!list.items.length;
      const mark=field(compose,'Song time',engine.time(draft?.ms??runtime().getPosition()*1000));
      const text=add(add(compose,'label','Private note'),'textarea');text.rows=2;text.maxLength=400;
      text.value=draft?.body??'';text.placeholder='Which part would you like to change?';
      const id=uuid();
      button(compose,'Save note',()=>run(async s=>{
        const ms=engine.parse(mark.value);
        if(ms>duration()||!text.value.trim())throw Error('Add a note at a time inside the song.');
        const saved=await call('revision_add',{note:id,mix:await audio.mixFingerprint(),ms,body:text.value.trim()},s);
        draft=null;filter='open';await load(s,saved.note);
      }),'vi-primary');
      const bar=row(panel),choose=select(bar,'Show notes',[['open','Open'],['deferred','Deferred'],['resolved','Resolved'],['all','All notes']]);
      button(bar,'Refresh revisions',()=>run(load));
      choose.value=filter;
      const cards=add(panel,'div');
      choose.onchange=()=>{
        filter=choose.value;cards.replaceChildren();
        for(const n of list.items.filter(x=>filter==='all'||x.state===filter)){
          const b=box(cards);
          add(b,'small',header(n));add(b,'h3',n.body);
          note(b,n.state+' · '+n.edits.length+' edits'+(n.edits.some(e=>e.phase==='done')?' · Feedback received':''));
          button(b,'Review note',()=>showNote(n),'vi-primary');
        }
        if(!cards.children.length)note(cards,'No notes here yet. Add a note or choose Add to revisions in Phone feedback.');
      };
      choose.onchange();
    }
    function header(n){
      return engine.time(n.position_ms)+' · '+(n.review_id?['Open','Balanced','Forward'][n.variant]+' · Phone':'Studio')+
        ' · '+new Date((n.review_date??n.created_at)*1000).toLocaleDateString();
    }
    function showNote(n){
      stop();panel.replaceChildren();root.scrollTop=0;
      const reload=s=>load(s,n.note_id);
      const nav=row(panel);
      button(nav,'All notes',()=>{filter='all';return run(load);});
      button(nav,'Refresh result',()=>run(reload));
      const title=box(panel);add(title,'small',header(n));add(title,'h3',n.body);
      if(n.review_id){
        const info=add(title,'details');
        add(info,'summary','Reviewed version');
        note(info,'Review '+n.review_id.slice(0,8)+' · Recording '+n.source_hash.slice(0,10)+(n.recipe_hash?' · Settings '+n.recipe_hash.slice(0,10):''));
      }
      const controls=row(title);
      for(const [state,text] of [['open','Reopen'],['deferred','Defer'],['resolved','Resolve'],['remove','Remove note']]){
        if(n.state===state)continue;
        button(controls,text,()=>run(async s=>{
          if(state==='remove'&&!confirm('Remove this note, linked revision feedback and preferences? Saved mixes stay in Studio.'))return;
          await call('revision_state',{note:n.note_id,state,version:Number(n.version)},s);
          filter=state==='remove'?'open':state;
          await load(s);
        }));
      }
      const aligned=n.mix_key===mix&&n.media_revision===assets.revision;
      if(!aligned&&rows.length&&assets.master){
        const reference=add(title,'details');
        add(reference,'summary','Listen to the saved recording');
        note(reference,'Use this recording as a timing reference. It may differ from the version originally reviewed.');
        const el=add(reference,'audio');el.controls=true;el.preload='none';el.src=assets.master;
        el.onloadedmetadata=()=>{if(n.position_ms<el.duration*1000)el.currentTime=n.position_ms/1000;};
      }
      if(n.state==='open'&&rows.length&&!queue.size){
        const editor=add(panel,'details','','sm-box');
        editor.open=!n.edits.length;
        add(editor,'summary',n.edits.length?'Try another edit':'Find the passage');
        const bounds=engine.centered(Number(n.position_ms),duration());
        const fields=add(editor,'div','','sm-pair');
        const start=field(fields,'Start',engine.time(bounds.start)),end=field(fields,'End',engine.time(bounds.end));
        if(!aligned)note(editor,'This review uses another timeline or older settings. Listen to this arrangement and verify the location before editing.');
        else if(n.review_id)note(editor,'You are editing the underlying mix. Master processing and temporary vocal lifts are excluded.');
        const align=aligned?null:tick(editor,'I checked the location in this arrangement');
        const actions=row(editor);
        const go=button(actions,'Inspect passage',()=>run(async s=>{
          const range=engine.span(engine.parse(start.value),engine.parse(end.value),duration());
          await inspect(s,area,n,range,!!align?.checked);
        }),'vi-primary');
        const area=add(editor,'div');
        const update=()=>{stop();area.replaceChildren();go.disabled=!!align&&!align.checked;};
        start.oninput=end.oninput=()=>{if(align)align.checked=false;update();};
        if(align)align.onchange=update;
        button(actions,'Listen here',()=>run(async s=>{
          const range=engine.span(engine.parse(start.value),engine.parse(end.value),duration());
          await pass(range,[],0,0,s);
          notify('Listen again or adjust the times before you edit.');
        }));
        update();
      }else if(!rows.length){
        note(title,'This recording has no separate editable stems. Listen in Master & review and keep this note for the next arrangement.');
        if(assets.master){
          const el=add(title,'audio');el.controls=true;el.preload='metadata';el.src=assets.master;
          el.onloadedmetadata=()=>{if(n.position_ms<el.duration*1000)el.currentTime=n.position_ms/1000;};
        }
      }
      if(n.versions?.length&&versions)button(title,'Open mix versions',()=>run(s=>versions.open(s)));
      if(n.edits.length)add(panel,'h3','Revision history');
      for(const e of n.edits)historyCard(e,n,reload);
    }
    async function pass(span,lanes,solo,omit,signal,inspectOnly=false,analyze=null){
      const r=runtime();
      if(!whole.safe()||!audio.canInspect()||r.isPlaying()||r.inspectionClock().loop)
        throw Error('Load all stems, finish recording and stop playback and looping first.');
      const stamp=whole.key(),original=r.getPosition();
      const length=inspectOnly?Math.max(400,span.end-span.start):span.length;
      const from=inspectOnly?Math.min(span.start,duration()-length):span.from;
      const release=r.inspectionEdit(lanes,solo,'',omit);
      try{
        const captured=await whole.pass(from/1000,length/1000,[],stamp,signal,t=>notify('Listening · '+t),null,analyze||engine.capture,inspectOnly);
        if(analyze)return captured;
        if(captured.data.length<length*96)throw Error('The passage ended early. Choose a shorter section and listen again.');
        return captured;
      }finally{
        release();
        if(audio.canInspect()&&!r.isPlaying())await r.seekTo(original);
      }
    }
    async function inspect(signal,area,n,range,aligned){
      area.replaceChildren();
      if(mix!==await audio.mixFingerprint())throw Error('The mix changed. Refresh this note before comparing.');
      const original=await pass(range,[],0,0,signal,true);
      const state=studio().getMixState();
      const options=engine.candidates(rows,state,original.readings,range);
      if(!options.length)throw Error('No audible stem is available at this time. Check placement, mute and source status.');
      const sel=select(area,'Stem at this passage',options.map(x=>[x.id,x.name+' · '+x.db.toFixed(1)+' dBFS RMS']));
      const form=add(area,'div');
      sel.onchange=()=>{
        stop();form.replaceChildren();
        const target=options[sel.selectedIndex];
        note(form,(target.competing?'Possible vocal overlap. Both tracks have midrange energy. ':'')+
          'Audible here · '+target.name+' · '+target.clips.map(c=>engine.time(c.timelineStart*1000)).join(', ')+
          ' clip start. Edits follow the arrangement time.');
        const controls=row(form);
        for(const [title,solo,omit] of [['Full mix',0,0],['Solo stem',target.id,0],['Without stem',0,target.id]])
          button(controls,title,()=>run(async s=>{await pass(range,[],solo,omit,s);notify('Playback restored.');}));
        const mode=select(form,'Proposed move',[
          ['lower','Lower this stem'],['lift','Lift this stem'],['left','Pan left'],['right','Pan right']
        ]);
        mode.value=target.voice?'lift':'lower';
        const adjust=add(form,'div');
        mode.onchange=()=>{
          stop();adjust.replaceChildren();
          const pan=['left','right'].includes(mode.value),control=pan?'pan':'volume',sign=['left','lower'].includes(mode.value)?-1:1;
          const suggestion=engine.suggest(list.active,target.id,control,sign*(pan?10:15));
          const slider=field(adjust,pan?'Pan amount':'Level change','1','range');
          slider.min='1';slider.max=pan?'50':'60';slider.value=String(Math.abs(suggestion.amount));
          const summary=add(adjust,'strong');
          const graph=add(adjust,'div','','sr-graph');
          const times=add(adjust,'div','','sr-axis');
          add(times,'span',engine.time(range.from));add(times,'span',engine.time(range.from+range.length));
          const px=ms=>100*(ms-range.from)/range.length;
          graph.style.setProperty('--left',px(range.start)+'%');
          graph.style.setProperty('--right',px(range.end)+'%');
          if(n.position_ms>=range.from&&n.position_ms<=range.from+range.length&&n.mix_key===mix){
            const pin=add(graph,'i');pin.style.left=px(n.position_ms)+'%';pin.title='Note at '+engine.time(n.position_ms);
          }
          if(suggestion.match)note(adjust,'My Soundbase · Using '+amountText(control,suggestion.amount)+' from edit '+suggestion.match.id.slice(0,8)+' on this stem and song.');
          else note(adjust,'Standard starting point. This changes only the passage. EQ and compressor inserts affect the whole stem.');
          const comparison=add(adjust,'div');
          slider.oninput=()=>{
            stop();comparison.replaceChildren();
            const amount=Number(slider.value)*sign;
            summary.textContent=target.name+' · '+amountText(control,amount)+' · '+engine.time(range.start)+' – '+engine.time(range.end);
            slider.setAttribute('aria-valuetext',amountText(control,amount));
            const y=50-amount/(pan?50:60)*42;
            const corner=(ms,level)=>px(ms)+'% '+level+'%';
            graph.style.setProperty('--line','polygon('+['0 48%',corner(range.start,48),corner(range.start+60,y-2),
              corner(range.end-60,y-2),corner(range.end,48),'100% 48%','100% 52%',corner(range.end,52),
              corner(range.end-60,y+2),corner(range.start+60,y+2),corner(range.start,52),'0 52%'].join(',')+')');
            try{
              const lane=engine.lane(target.id,state.stems[target.id],control,amount,range);
              preview(comparison,n,range,lane,amount,aligned);
            }catch(err){note(comparison,err.message);}
          };
          slider.oninput();
        };
        mode.onchange();
      };
      sel.onchange();notify(options.length+' audible stems in this passage.');area.scrollIntoView({block:'nearest'});
    }
    async function current(n,signal){
      if(!whole.safe()||!audio.canInspect()||mix!==await audio.mixFingerprint())throw Error('Audio or settings changed. Refresh the note.');
      const fresh=await call('revision_list',{},signal);
      if(fresh.stamp!==list.stamp||!fresh.items.some(x=>x.note_id===n.note_id&&x.state==='open'&&x.version===n.version))
        throw Error('The note or your learning changed. Refresh and compare again.');
      if(mix!==await audio.mixFingerprint())throw Error('The current arrangement changed. Refresh the note.');
      signal.throwIfAborted();
    }
    function preview(host,n,range,lane,amount,aligned){
      const bar=row(host),recordings=[],frames=range.length*48;
      const status=note(host,'Listen to both passes in the full mix before applying.');
      const listen=add(host,'div');
      for(let i=0;i<2;i++){
        button(bar,i?'Play revision':'Play original',()=>run(async s=>{
          await current(n,s);
          const passAudio=await pass(range,i?[lane]:[],0,0,s);
          const bytes=engine.pcm(passAudio,frames);
          recordings[i]={...passAudio,bytes,hash:await fingerprint(bytes)};
          notify('Pass complete. Original recording preserved.');
          status.textContent=(recordings[0]?'Original '+db(recordings[0].peak):'Play original')+' · '+
            (recordings[1]?'Revision '+db(recordings[1].peak):'Play revision')+' · Sample peaks';
          listen.replaceChildren();apply.disabled=true;
          if(!recordings[0]||!recordings[1])return;
          if(recordings[0].hash===recordings[1].hash)throw Error('The two passes are identical. Change the target or amount.');
          apply.disabled=false;
          const matches=tick(listen,'Match playback levels for replay only');
          matches.onchange=stop;
          const replay=row(listen),host=add(listen,'div');
          recordings.forEach((r,index)=>button(replay,index?'Replay revision':'Replay original',()=>{
            const target=matches.checked?Math.min(...recordings.map(p=>p.rms)):0;
            play(host,engine.pcm(r,frames,target),null);
          }));
        }));
      }
      const buttons=row(host);
      button(buttons,'Keep original',()=>{stop();showNote(n);notify('Original kept. Nothing applied.');});
      const apply=button(buttons,'Apply revision',()=>run(async signal=>{
        if(apply.disabled||queue.size)return;
        await current(n,signal);
        const edit=uuid(),title='Before revision '+edit.slice(0,8)+' · '+engine.time(range.start);
        const session=window.StonefellowStemSessionSafetyV216Runtime;
        const checkpoint=session?.revisionCheckpoint?await session.revisionCheckpoint(title):
          Number((await studio().mixRequest('save',{mix_id:0,mix_name:title,state:studio().getMixState()})).mix_id);
        if(!checkpoint)throw Error('The checkpoint could not be confirmed. Retry before applying.');
        await current(n,signal);
        const [a,b]=recordings;
        runtime().inspectionEdit([lane],0,'revision:'+edit);
        apply.disabled=true;
        const after=await audio.mixFingerprint();
        const actual=studio().getMixState().stems[lane.id].automation[lane.parameter];
        invalidate();
        if(mix===after||JSON.stringify(actual)!==JSON.stringify(lane.points)){
          runtime().revisionHistory('revision:'+edit,'undo');
          throw Error('Studio could not verify the automation. Review the checkpoint.');
        }
        const receipt={edit,note:n.note_id,version:Number(n.version),stamp:list.stamp,stem:lane.id,control:lane.parameter,amount,
          start:range.start,end:range.end,from:range.from*48,frames,checkpoint,before:mix,after,
          peakA:a.peak,peakB:b.peak,rmsA:a.rms,rmsB:b.rms,original:a.hash,changed:b.hash,heard:true,confirmed:true,aligned};
        queue.set(edit,{receipt});persist();
        pair={edit,after,clips:[a.bytes,b.bytes]};
        try{await flush();}
        catch{
          panel.replaceChildren();
          add(panel,'h3','Applied locally · History pending');
          note(panel,'Retry saves only the decision. Use the editor’s Undo to restore the checkpoint.');
          button(panel,'Retry history save',()=>run(async s=>{await flush();await load(s,n.note_id);}));
          button(panel,'All notes',()=>run(load));
          return;
        }
        await load(signal,n.note_id);
        notify('Revision applied · Checkpoint #'+checkpoint+' · History only.');
        panel.querySelector('.sr-history')?.scrollIntoView({block:'nearest'});
      }),'vi-primary');
      apply.disabled=true;
    }
    function historyCard(e,n,reload){
      const id=e.edit_id,d=e.details,card=box(panel);card.classList.add('sr-history');
      const atRevision=e.media_revision===assets.revision&&d.after===mix&&!Number(e.undone);
      const action=(op,text)=>button(actions,text,()=>run(async s=>{
        if(op==='forget'&&!confirm('Forget this preference permanently? The edit stays in history.'))return;
        await call('revision_change',{edit:id,version:Number(e.version),op},s);await reload(s);
      }));
      add(card,'small','Edit '+id.slice(0,8)+' · Checkpoint #'+d.checkpoint);
      const checkpoint=add(card,'details');
      add(checkpoint,'summary','Find checkpoint #'+d.checkpoint);
      note(checkpoint,'Before revision '+id.slice(0,8)+' · '+engine.time(d.start));
      note(checkpoint,'Save your current mix first. Find this name in Session checkpoints or saved mixes to recover the earlier settings.');
      add(card,'h3',name(e.stem_id)+' · '+label(e));
      note(card,'Sample peak '+db(d.peakA)+' → '+db(d.peakB)+' · RMS '+db(d.rmsA)+' → '+db(d.rmsB));
      const undone=!!Number(e.undone),learn=Number(e.learning);
      const state=undone?'Undone':atRevision?'Current mix':'Earlier settings or recording';
      note(card,state+' · '+(Number(e.kept)?'Kept':'Awaiting artist decision')+' · '+
        (undone?'Learning inactive':learn===1?'Learning for this song':learn===2?'Paused':learn<0?'Preference forgotten':'History only'));
      if(e.review_id){
        const result=e.phase==='done'?['Original preferred','Revision preferred','No difference','Needs work'][e.winner]:
          e.phase==='open'?'Waiting for feedback':'Transfer incomplete';
        add(card,'strong','Phone · '+result);
        for(const entry of e.notes)add(card,'p',(entry.variant?'Revision':'Original')+' · '+engine.time(entry.ms)+' — '+entry.text);
      }
      const actions=row(card);
      if(atRevision||undone&&d.before===mix)button(actions,undone?'Redo revision':'Undo revision',()=>run(async s=>{
        if(!runtime().revisionHistory('revision:'+id,undone?'redo':'undo'))
          throw Error('This is no longer the latest edit. Use your named checkpoint in saved mixes or Session.');
        invalidate();await serial.catch(()=>{});await reload(s);
        if(queue.size)notify('History pending. Choose All notes to retry.');
      }));
      if(atRevision&&!Number(e.kept))action('keep','Keep revision');
      if(!undone){
        if(learn===1)action('pause','Pause learning');
        if(learn===2)action('resume','Resume learning');
        if(learn>0)action('forget','Forget preference');
        if(learn===0&&Number(e.kept)&&atRevision&&(!e.review_id||e.phase==='done'&&Number(e.winner)===1))
          action('learn','Learn for this song');
      }
      if(e.review_id&&e.phase!=='done')
        button(actions,'Revoke review',()=>run(async s=>{await call('delete',{id:e.review_id},s);await reload(s);}));
      if(atRevision){
        if(pair?.edit===id){
          const host=add(card,'div');
          button(actions,'Hear original',()=>play(host,pair.clips[0],null));
          button(actions,'Hear revision',()=>play(host,pair.clips[1],null));
          if(!e.review_id&&learn===0)share(card,e,reload);
        }else if(!e.review_id)note(card,'Preview audio was cleared. Start a new comparison to share a verified pair.');
        button(card,'Check revised master',plan,'vi-primary');
        note(card,'Build a fresh production plan and verify the full WAV before approving a separate copy.');
      }
    }
    function share(card,e,reload){
      const area=add(card,'details');
      add(area,'summary','Ask for a second listen');
      const d=e.details;
      note(area,'Blind A/B · '+engine.time(d.from/48)+' – '+engine.time((d.from+d.frames)/48)+
        ' · Two clips only. Feedback clears the audio. Reviews expire in 24 hours.');
      if(!list.devices.length){note(area,'Connect and approve a VP3 Phone with private Agent access.');return;}
      const dest=select(area,'Review on',[['','Select approved phone'],...list.devices.map(v=>[v.id,v.name])]);
      const agree=tick(area,'Share these two passages privately with the selected phone');
      const send=button(area,'Send A/B review',()=>run(async signal=>{
        const device=list.devices.find(v=>v.id===dest.value);
        if(!device||!agree.checked||pair?.edit!==e.edit_id||pair.after!==await audio.mixFingerprint())
          throw Error('Mix or destination changed. Refresh the comparison.');
        const {id}=await call('begin',{goal:'revision',edit:e.edit_id,source:pair.after,from:d.from,frames:d.frames,
          device:device.id,binding:device.binding,approved:true},signal);
        let submitted=false;
        try{
          for(const [variant,bytes] of pair.clips.entries()){
            for(let offset=0,part=0;offset<bytes.byteLength;offset+=piece,part++){
              const chunk=bytes.slice(offset,offset+piece);
              await call('put',{id,variant,part,digest:await audio.hex(chunk)},signal,chunk);
            }
          }
          if(pair.after!==await audio.mixFingerprint())throw Error('The mix changed during transfer.');
          submitted=true;
          const sent=await call('send',{id},signal);
          await reload(signal);
          notify('Sent to '+device.name+' · '+(sent.notice?'Notification queued.':'Open Phone → Requests.'));
        }catch(err){
          if(!submitted)await call('delete',{id}).catch(()=>{});
          if(submitted)throw Error('Refresh result before resending to check the delivery.');
          throw err;
        }
      }),'vi-primary');
      send.disabled=true;
      dest.onchange=()=>{agree.checked=false;send.disabled=true;};
      agree.onchange=()=>{send.disabled=!agree.checked||!dest.value;};
    }
    return {load,stop};
  }
  window.VP3Revisions=Object.freeze({attach});
})();
