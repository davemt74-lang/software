(()=>{
  'use strict';
  const whole=window.VP3WholeMix;
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const intent=text=>/\b(?:refine|optimi[sz]e|fine[- ]?tune) (?:my |the |this )?(?:(?:whole|full|entire) )?mix\b/i.test(text);
  // Only the latest pair can be replayed. Never serialize the buffers.
  let pair=null;
  window.addEventListener('pagehide',()=>{pair=null;});
  window.addEventListener('stonefellow:stem-media-offline',()=>{pair=null;});
  function add(parent,tag,text=''){
    const el=document.createElement(tag);el.textContent=text;parent.append(el);return el;
  }
  function button(row,label,fn){
    const el=add(row,'button',label);el.type='button';el.onclick=fn;return el;
  }
  function select(box,name,options){
    const el=add(add(box,'label',name),'select');
    el.setAttribute('aria-label',name);
    for(const [value,text] of options)el.add(new Option(text,value));
    return el;
  }
  function dialog(title){
    const box=add(document.body,'dialog');
    box.className='vp3-stem-analysis vp3-trim-preview vp3-refine';
    box.setAttribute('aria-label',title);add(box,'h2',title);
    let resolve;
    const result=new Promise(done=>{resolve=done;});
    const dismiss=()=>box.querySelector('[data-cancel]').click();
    function open(row,cancel){
      button(row,'Cancel',cancel).dataset.cancel='';
      box.onkeydown=e=>e.stopPropagation();
      box.oncancel=e=>{e.preventDefault();cancel();};
      document.addEventListener('visibilitychange',dismiss);
      window.addEventListener('pagehide',dismiss);
      box.showModal();return result;
    }
    function close(value){
      document.removeEventListener('visibilitychange',dismiss);
      window.removeEventListener('pagehide',dismiss);
      box.close();box.remove();resolve(value);
    }
    return {box,open,close};
  }
  function run(message,api){
    if(!whole.safe())throw Error('Load all audio and finish recording first.');
    const {box,open,close}=dialog('Refine mix');
    add(box,'p','Listen from the playhead or loop start. Studio plays the original and up to three variations. You approve every edit.');
    const goal=select(box,'Mix goal',[['peak','More headroom'],['lufs','Lower loudness'],['vocal','Bring vocals forward']]);
    const target=select(box,'Target',[]);
    const duration=select(box,'Passage length',[10,5,15,30].map(n=>[n,n+' seconds']));
    const info=add(box,'p');
    const goals={
      peak:[[-3,-6,-9],' dBFS peak','Reduce the strongest stems to limit sample peaks.'],
      lufs:[[-14,-16,-18],' LUFS','Reduce the strongest stems to lower passage loudness.'],
      vocal:[[1,2,3],' dB','Reduce overlapping backing stems. Vocal level is measured relative to the backing before bus effects.']
    };
    goal.value=/vocal|vox/i.test(message)?'vocal':/loudness|lufs/i.test(message)?'lufs':'peak';
    goal.onchange=()=>{
      const [values,unit,description]=goals[goal.value];
      target.replaceChildren();
      for(const n of values)target.add(new Option((n>0?'+':'')+n+unit,n));
      info.textContent=description+' Each pass can lower up to four stems by up to 3 dB from the original. Only measurements and editor state go to Studio.';
    };
    goal.onchange();
    const list=add(box,'section'),status=add(box,'p');status.setAttribute('role','status');
    const row=add(box,'div');
    let active=null;
    const start=button(row,'Start refinement',async()=>{
      if(active)return;
      const controller=active=new AbortController(),signal=controller.signal;
      for(const el of [goal,target,duration,start])el.disabled=true;
      list.replaceChildren();
      try{
        if(!whole.safe())throw Error('Load all audio and finish recording first.');
        const r=runtime(),state=window.StonefellowStemStudioV91.getAgentState();
        const mixKey=whole.key(),loop=state.loop;
        const from=loop?.active?loop.start:Math.max(0,r.getPosition());
        const seconds=Math.min(Number(duration.value),(loop?.active?loop.end:state.duration)-from);
        if(!Number.isFinite(seconds)||seconds<.4)throw Error('Move the playhead earlier or extend the loop.');
        const measure=async(label,time,moves,retain)=>{
          const progress=text=>{status.textContent=label+' · '+text;};
          progress('Preparing playback…');
          const m=await whole.pass(from,time,moves,mixKey,signal,progress,retain);
          add(list,'p',label+' · '+m.peak+' dBFS · '+m.lufs+' LUFS');
          progress('Checking the result…');
          return m;
        };
        pair=null;
        let a,b,last;
        const original=await measure('Original',seconds,[],buf=>{a=buf;});
        const refinement={goal:goal.value,target:Number(target.value),original,trials:[]};
        const trials=refinement.trials;
        for(;;){
          signal.throwIfAborted();
          const {stems,buses,clips,master,tempo,media_health,recording,live_mix}=state;
          const {step}=await api({action:'refine_step',state:{stems,buses,clips,master,tempo,loop,media_health,recording,live_mix},refinement},signal);
          signal.throwIfAborted();
          if(!whole.current({mixKey}))throw Error('Mix changed. Start a fresh comparison.');
          const winner=step.next?step.best:step.preview?.refinement.pass;
          if(winner&&winner===trials.length)b=last;
          if(!step.next){
            if(winner&&b)pair={a,b,token:step.preview.refinement.token,mixKey};
            close({choice:'measured',mixKey,refinement});return;
          }
          const {token,moves}=step.next;
          if(trials.length>=3||!moves?.length||moves.length>4||moves.some(m=>!Number.isFinite(m.after)||
            m.after< -12||m.after>=m.before||m.before-m.after>3.00001))throw Error('Variation outside mix limits.');
          last=null;
          const reading=await measure('Pass '+(trials.length+1),original.seconds,moves,buf=>{last=buf;});
          trials.push({token,reading});
        }
      }catch(e){
        if(signal.aborted){close({choice:'cancel'});return;}
        status.textContent=e.message;
        for(const el of [goal,target,duration,start])el.disabled=false;
      }finally{active=null;}
    });
    return open(row,()=>{
      if(active){status.textContent='Restoring the original mix…';active.abort();}
      else close({choice:'cancel'});
    });
  }

  // Match to the quieter passage, then apply a common safety margin to both.
  function gains(plan){
    const both=[plan.a,plan.b],target=Math.min(plan.a.lufs,plan.b.lufs);
    const db=both.map(m=>target-m.lufs);
    const reduction=Math.max(0,...both.map((m,i)=>m.peak+db[i]+1));
    return db.map(g=>10**((g-reduction)/20));
  }
  function wav(buffers,scale,n){
    const rate=buffers[0].sampleRate,size=(buffers.length*n+(buffers.length-1)*rate)*4;
    const data=new DataView(new ArrayBuffer(44+size));
    const text=(at,s)=>{for(let i=0;i<s.length;i++)data.setUint8(at+i,s.charCodeAt(i));};
    const u32=(at,value)=>data.setUint32(at,value,true);
    const u16=(at,value)=>data.setUint16(at,value,true);
    text(0,'RIFF');u32(4,size+36);text(8,'WAVEfmt ');u32(16,16);u16(20,1);u16(22,2);
    u32(24,rate);u32(28,rate*4);u16(32,4);u16(34,16);text(36,'data');u32(40,size);
    buffers.forEach((buffer,index)=>{
      const offset=44+index*(n+rate)*4;
      for(let c=0;c<2;c++){
        const samples=buffer.getChannelData(c);
        for(let j=0;j<n;j++){
          const v=Math.min(1,Math.max(-1,samples[j]*scale[index]));
          data.setInt16(offset+4*j+c*2,Math.round(v*32767),true);
        }
      }
    });
    return new Blob([data],{type:'audio/wav'});
  }
  function download({a,b},scale,n){
    const link=document.createElement('a');
    link.href=URL.createObjectURL(wav([a,b],scale,n));
    link.download='VP3-level-matched-AB.wav';link.click();
    setTimeout(()=>URL.revokeObjectURL(link.href),30000);
  }
  function compare(plan){
    const info=plan.refinement,clips=pair;
    const valid=()=>clips&&clips===pair&&clips.token===info.token&&clips.mixKey===plan.mixKey&&whole.current(plan);
    if(!valid())throw Error('This comparison expired. Refine the mix again.');
    const {box,open,close}=dialog('Review best pass');
    add(box,'p',info.title);
    const table=add(box,'table'),head=add(table,'tr');
    for(const label of ['Pass','Peak (dBFS)','LUFS','Goal gap ('+(info.goal==='lufs'?'LU':'dB')+')'])add(head,'th',label);
    for(const m of [{pass:0,...plan.a},...info.passes]){
      const tr=add(table,'tr');
      if(m.pass===info.pass)tr.className='chosen';
      add(tr,'th',m.pass===info.pass?'B · '+m.pass:m.pass||'A');
      for(const val of [m.peak,m.lufs,m.error??'—'])add(tr,'td',val);
    }
    for(const label of plan.labels)add(box,'p',label);
    const n=Math.min(clips.a.length,clips.b.length),scale=gains(plan);
    const seconds=n/clips.a.sampleRate;
    const status=add(box,'p','Play either version at its measured level.');status.setAttribute('role','status');
    const row=add(box,'div');
    let source=null,closed=false;
    function stop(){
      if(!source)return;
      source.onended=null;source.stop();source.disconnect();source=null;
    }
    async function play(side){
      try{
        const r=runtime(),ctx=r.getContext();
        if(ctx.state==='suspended')await ctx.resume();
        if(closed)return;
        if(!valid())throw Error('Mix changed. Start a new comparison.');
        r.pause();stop();
        source=ctx.createBufferSource();source.buffer=clips[side];
        source.connect(ctx.destination);
        source.onended=()=>{source.disconnect();source=null;status.textContent='Choose the version you prefer.';};
        source.start(0,0,seconds);status.textContent='Playing '+side.toUpperCase()+'…';
      }catch(e){status.textContent=e.message;}
    }
    button(row,'Play A',()=>play('a'));button(row,'Play B',()=>play('b'));
    button(row,'Stop',()=>{stop();status.textContent='Stopped.';});
    add(box,'p','The WAV matches loudness for listening. A plays first, then one second of silence. B starts at '+(seconds+1).toFixed(2)+'s. No audio is uploaded.');
    button(add(box,'div'),'Download A/B WAV',()=>{
      if(valid())download(clips,scale,n);
      else status.textContent='Mix changed. Start a new comparison.';
    });
    if(window.VP3StemListening)button(add(box,'div'),'AI listening',()=>{
      if(!valid()){status.textContent='Mix changed. Start a new comparison.';return;}
      stop();window.VP3StemListening.open({clips,plan,valid,n});
    });
    function finish(choice){
      closed=true;stop();
      if(choice!=='cancel')pair=null;
      close({choice,reading:plan.b});
    }
    const actions=add(box,'div');
    button(actions,'Apply B',()=>finish('apply'));button(actions,'Keep A',()=>finish('reject'));
    return open(actions,()=>finish('cancel'));
  }
  window.VP3StemRefinement=Object.freeze({intent,run,compare,wav});
})();
