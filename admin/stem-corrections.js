(()=>{
  'use strict';
  const clamp=(n,min,max)=>Math.min(max,Math.max(min,n));
  const scopes={history:'History only',song:'Learn for this song',workspace:'Learn for my similar sources'};
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const supported=(source,e)=>!!e&&(['peak','clip'].includes(e.code)||(e.code==='balance'&&source.key!=='mix'&&source.channels===2));
  const baseline=e=>e.code==='balance'?clamp(Math.round(Math.abs(e.value)*1.5),10,40):
    e.code==='peak'?clamp(Math.round((e.value+1.5)*10),10,60):30;
  function range(start,end,duration){
    const to=Math.min(duration,Math.max(start+1600,Math.min(start+6500,end+1200)));
    const from=Math.max(0,Math.min(start-1200,to-2500));
    if(to-from<400||from>=end||to<=start)throw Error('Choose a longer passage in the current arrangement.');
    return {from,to};
  }
  function strength(t,{from,to}){
    return clamp(Math.min((t-from)/60,(to-t)/60),0,1);
  }
  function sample(points,t,base){
    if(!points.length)return base;
    const i=points.findIndex(p=>p.t>=t);
    if(i<0)return points.at(-1).v;
    if(i===0)return points[0].v;
    const a=points[i-1],b=points[i];
    return a.v+(b.v-a.v)*(t-a.t)/Math.max(.0001,b.t-a.t);
  }
  function changeLane(id,mix,e,span,amount){
    const pan=e.code==='balance',parameter=pan?'pan':'volume';
    const prev=mix.automation[parameter]||[];
    const times=new Set(prev.map(p=>p.t));
    for(const ms of [span.from,span.from+60,span.to-60,span.to])times.add(ms/1000);
    if(times.size>64||new Set(prev.map(p=>p.t)).size!==prev.length)
      throw Error('Simplify the existing automation lane before applying a passage edit.');
    const points=[...times].sort((a,b)=>a-b).map(t=>{
      const base=sample(prev,t,mix[parameter]),weight=strength(t*1000,span);
      const v=pan?clamp(base+Math.sign(e.value)*weight*amount/100,-1,1):base*(1+weight*(10**(-amount/200)-1));
      return {t,v};
    });
    if(!points.some(p=>Math.abs(p.v-sample(prev,p.t,mix[parameter]))>1e-6))throw Error('No audible automation change is available.');
    return {id,parameter,points};
  }
  function measure(b){
    const l=b.getChannelData(0),r=b.getChannelData(b.numberOfChannels-1);
    let left=0,right=0,top=0,full=0;
    for(let i=0;i<b.length;i++){
      const a=l[i],c=r[i];left+=a*a;right+=c*c;top=Math.max(top,Math.abs(a),Math.abs(c));
      full+=Number(Math.abs(a)>=.99997)+Number(b.numberOfChannels>1&&Math.abs(c)>=.99997);
    }
    const sum=left+right;
    if(!Number.isFinite(sum)||sum<=1e-15)throw Error('No measurable sound here. Check mute and solo, then try again.');
    const db=n=>Number(Math.max(-180,20*Math.log10(n)).toFixed(2));
    return {peak:db(top),rms:db(Math.sqrt(sum/(b.length*2))),right:Number((100*right/sum).toFixed(1)),full};
  }
  function scale(e,span,amount,channel,t){
    if(e.code==='balance'&&channel!==(e.value>0?0:1))return 1;
    return 1+strength(t,span)*(10**(-amount/200)-1);
  }
  function masterPass(ctx,b,e,span,amount){
    const out=ctx.createBuffer(b.numberOfChannels,(span.to-span.from)*48,48000);
    for(let c=0;c<b.numberOfChannels;c++){
      const src=b.getChannelData(c),dst=out.getChannelData(c);
      for(let i=0;i<dst.length;i++)dst[i]=src[span.from*48+i]*scale(e,span,amount,c,span.from+i/48);
    }
    return out;
  }
  // The copy keeps every decoded frame. Only the comparison window changes.
  function wav(b,e,span,amount){
    const channels=Array.from({length:b.numberOfChannels},(_,c)=>b.getChannelData(c));
    const stride=channels.length*4,size=b.length*stride,data=new ArrayBuffer(44+size),v=new DataView(data);
    function str(offset,s){for(let i=0;i<s.length;i++)v.setUint8(offset+i,s.charCodeAt(i));}
    const word=(i,x)=>v.setUint16(i,x,true),dword=(i,x)=>v.setUint32(i,x,true);
    str(0,'RIFF');dword(4,36+size);str(8,'WAVEfmt ');dword(16,16);word(20,3);word(22,channels.length);
    dword(24,48000);dword(28,48000*stride);word(32,stride);word(34,32);str(36,'data');dword(40,size);
    let pos=44;
    for(let i=0;i<b.length;i++)for(let c=0;c<channels.length;c++){
      const x=channels[c][i];
      v.setFloat32(pos,i>=span.from*48&&i<span.to*48?x*scale(e,span,amount,c,i/48):x,true);pos+=4;
    }
    return data;
  }
  function play(ctx,buf,signal){
    const src=ctx.createBufferSource();src.buffer=buf;src.connect(ctx.destination);
    return new Promise((resolve,reject)=>{
      const abort=()=>{try{src.stop();}catch{}reject(signal.reason);};
      signal.addEventListener('abort',abort,{once:true});
      src.onended=()=>{signal.removeEventListener('abort',abort);src.disconnect();resolve();};
      src.start();
    });
  }
  const linked=new Map();
  function attach({api,add,button,select,engine,time,types,notice}){
    const text=m=>m.peak+' dBFS peak · '+m.rms+' dB RMS · '+m.right+'% right · '+m.full+' full-scale';
    const contextOf=(id,s,marker)=>({id,key:s.key,marker,fingerprint:s.fingerprint});
    function sync(token,act){
      const entry=linked.get(token);
      if(!entry)return;
      entry.pending=entry.pending.then(()=>entry.receipt.then(({decision})=>api('correction_'+act,{decision}))).catch(()=>{
        notice('Edit changed locally. Could not update learning. Review the choice in Production history.');
      });
    }
    window.addEventListener('vp3:inspection-edit',({detail})=>sync(detail.token,detail.action));
    async function proposal(id,s,i,signal,options={}){
      return id?api('correction_proposal',{...contextOf(id,s,i),...options},signal):{amount:baseline(s.events[i]),count:0};
    }
    async function compare({source,row,event,marker,id,placement,signal,strategy='',vocal}){
      const live=source.key!=='master',stem=!!row.id,pan=event.code==='balance';
      const r=runtime(),whole=window.VP3WholeMix;
      if(!supported(source,event)||!engine.canInspect())throw Error('This marker is for review only.');
      if(r.isPlaying())r.pause();
      if(live&&(!placement||!whole.safe()||r.inspectionClock().loop))throw Error('Load all stems, turn off looping and select a visible placement.');
      const stamp=live?whole.key():'',mix=live?window.StonefellowStemStudioV91.getMixState().stems:null;
      let original,ctx;
      const verify=()=>{
        signal.throwIfAborted();
        if(!engine.canInspect()||r.isPlaying()||(live&&(!whole.safe()||r.inspectionClock().loop||whole.key()!==stamp)))
          throw Error('Audio or settings changed. Start a new comparison.');
      };
      if(source.key==='mix'){
        if(await engine.mixFingerprint()!==source.fingerprint)throw Error('Inspect the current mix again.');
      }else{
        const bytes=await (await engine.blobFor(row,signal)).arrayBuffer();
        if(await engine.hex(bytes)!==source.fingerprint)throw Error('The file has changed. Inspect this source again.');
        if(!live){
          if(source.duration*48*8>256*1024*1024)throw Error('This file exceeds the local copy budget.');
          original=await new OfflineAudioContext(2,1,48000).decodeAudioData(bytes);
          if(original.numberOfChannels>2)throw Error('Choose mono or stereo audio.');
        }
      }
      const span=live?range(Math.floor(placement.time*1000),Math.ceil(placement.end*1000),
        Math.min(Math.floor(r.inspectionClock().duration*1000),source.key==='mix'?source.duration:Infinity)):
        range(event.from,event.to,Math.min(source.duration,Math.floor(original.length/48)));
      const options=strategy?{strategy,vocal}:{};
      const effect=strategy?window.VP3Adaptive.effect(strategy,source,row,mix[row.id]):null;
      const hint=await proposal(id,source,marker,signal,options);
      verify();
      const ids=live?Object.keys(mix).map(Number):[],solo=ids.some(k=>mix[k].solo);
      const audible=k=>!mix[k].muted&&(!solo||mix[k].solo);
      if(vocal&&!audible(row.id))throw Error('Unmute the competing stem and try again.');
      const targets=stem?[row.id]:ids.filter(k=>audible(k)&&(mix[k].volume>0||mix[k].automation.volume?.length));
      const lanes=value=>targets.map(k=>changeLane(k,mix[k],event,span,value));
      const nonce=Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
      const box=add(document.body,'dialog','','vp3-inspect vi-correct');
      box.dataset.localInspection='';box.setAttribute('aria-label','Preview correction');
      box.onkeydown=e=>e.stopPropagation();
      let done,task=null,closed=false,url='',before=null,after=null,committing=false;
      const completion=new Promise(resolve=>{done=resolve;});
      function close(note=''){
        if(closed||committing)return;
        closed=true;task?.abort();ctx?.close().catch(()=>{});
        if(url)URL.revokeObjectURL(url);
        box.close();box.remove();done(note);
      }
      const head=add(box,'header');add(head,'h2','Preview correction');
      const cancel=button(head,'Close',()=>close());
      box.oncancel=e=>{e.preventDefault();close();};
      const abort=()=>close();
      signal.addEventListener('abort',abort,{once:true});
      add(box,'h3',row.name+' · '+time(span.from)+' – '+time(span.to));
      if(effect)add(box,'p',types[strategy][0]+' · Audition this passage. Apply adds one insert to the entire stem.','vi-note');
      const why=add(box,'details');
      add(why,'summary',types[strategy||event.code][0]+' · Why this change?');
      if(effect)add(why,'p',vocal?'Check the competing stem alongside the vocal. Overlap alone cannot establish masking.':
        strategy==='compression'?'Compare a threshold below the measured source peak. Keep the natural attack if it suits the part.':
        'One frequency band carries at least 45% of the measured energy. This can be intentional.');
      else add(why,'p',types[event.code][2](event.value)+' '+(pan?'Check the balance against the artist’s intended placement.':
        'Lowering the level creates room for peaks. It cannot reconstruct distortion already in the recording.'));
      if(hint.reasons?.length){
        const unit=n=>pan&&live?n+'% pan':(n/10).toFixed(1)+(strategy==='compression'?' dB below peak':' dB');
        add(why,'p','Marker alone · '+unit(hint.base)+'  →  With your choices · '+unit(hint.amount));
        add(why,'p','VP3 matches the source type, role and issue. The starting value has weight 2. Recent choices count more and this song counts twice. Keeping the original contributes half the tested strength.');
        for(const r of hint.reasons){
          const label={accept:'Accepted',adjust:'Adjusted to',reject:'Kept original after testing'}[r.choice];
          add(why,'p',(r.sameSong?'This song':'Similar source')+' · '+label+' '+unit(r.amount)+' · Weight '+r.weight,'vi-note');
        }
      }
      if(hint.suspended)add(box,'p','Personalization paused. Standard won three matching comparisons in a row. Teach a new setting or review your choices in My Soundbase.','vi-status');
      else add(box,'p',hint.count?'Suggested using '+hint.count+' matching private choice'+(hint.count===1?'':'s')+'.':
        'Based on this marker. No past choices used.','vi-note');
      const mode=select(box,'Listen in');
      if(stem&&!vocal)mode.add(new Option('Solo stem','solo'));
      if(!stem||audible(row.id))mode.add(new Option(live?'In the mix':'Saved song',live?'mix':'master'));
      if(!stem)mode.hidden=true;
      const amount=add(box,'label','','vi-amount'),title=add(amount,'span'),slider=add(amount,'input');
      Object.assign(slider,{type:'range',min:effect?.min??1,max:effect?.max??60,step:1,value:hint.amount});
      slider.setAttribute('aria-label','Correction strength');
      const pair=add(box,'div','','vi-pair');
      const a=add(pair,'section'),b=add(pair,'section');
      const first=button(a,'Play A · Original',()=>listen(false));
      const second=button(b,'Play B · Correction',()=>listen(true),'vi-primary');
      const readA=add(a,'p'),readB=add(b,'p');
      const status=add(box,'p','','vi-status');status.setAttribute('role','status');
      let scope;
      if(id){
        scope=select(box,'How VP3 uses this choice');
        for(const [value,label] of Object.entries(scopes))scope.add(new Option(label,value));
        add(box,'p','Private by default. Only similar-source choices contribute to Soundbase totals.','vi-note');
      }else add(box,'p','Local comparison. Save the inspection first to record a decision.','vi-note');
      const actions=add(box,'div','','vi-row vi-decide');
      const reject=button(actions,'Keep original',()=>decide(true));
      const accept=button(actions,live?'Apply correction':'Create WAV copy',()=>decide(false),'vi-primary');
      const val=()=>Number(slider.value);
      // A three-way vote is only available when the artist has a distinct
      // learned candidate. Freeze strengths and hide every cue until a pick.
      const switcher=add(box,'div','','vi-row');pair.before(switcher);
      const trio=add(box,'div','','vi-trio');pair.after(trio);trio.hidden=true;
      const labels={original:'Original',standard:'Standard',personal:'Personalized'};
      const values={original:0,standard:hint.base,personal:hint.amount};
      let trial=null;
      const description=n=>effect?effect.describe(n):pan&&live?'Pan '+n+'% '+(event.value>0?'right':'left'):
        'Reduce '+(pan?(event.value>0?'left ':'right '):'')+'by '+(n/10).toFixed(1)+' dB';
      function startTrial(blind){
        if(task||committing||trial)return;
        before=after=null;
        trial={blind,order:window.VP3Adaptive.order(blind),readings:{},pick:null,cards:[]};
        pair.hidden=amount.hidden=why.hidden=switcher.hidden=true;
        trio.hidden=false;
        for(const [i,key] of trial.order.entries()){
          const card=add(trio,'section'),letter='ABC'[i];
          const name=blind?letter:labels[key];
          const play=button(card,'Play '+name,()=>listen(key!=='original',key));
          const info=add(card,'p',blind?'Not yet played':key==='original'?'Unchanged':description(values[key]));
          const pick=button(card,'Choose '+name,()=>{
            if(task||committing||trial.pick||!complete())return;
            trial.pick=key;before=trial.readings.original;
            after=trial.readings[key==='standard'?'standard':'personal'];
            slider.value=values[key==='standard'?'standard':'personal'];
            for(const c of trial.cards){
              c.play.textContent=c.letter+' · '+labels[c.key];
              c.play.classList.toggle('vi-primary',c.key===key);
              c.info.textContent=(c.key==='original'?'':description(values[c.key])+' · ')+text(trial.readings[c.key]);
              c.pick.hidden=true;
            }
            why.hidden=false;
            status.textContent='You chose '+labels[key]+'. Confirm below or close without saving.';
            refresh();
          });
          trial.cards.push({key,play,info,pick,letter});
        }
        status.textContent=blind?'Listen to A, B and C in any order. Choose before the labels appear.':'Play all three versions, then choose one.';
        refresh();trial.cards[0].play.focus();
      }
      function complete(){return trial.order.every(key=>trial.readings[key]);}
      if(id&&hint.count&&hint.amount!==hint.base&&window.VP3Adaptive){
        button(switcher,'Compare three versions',()=>startTrial(false));
        button(switcher,'Blind comparison',()=>startTrial(true));
      }else{
        switcher.hidden=true;
        if(id&&hint.count)add(why,'p','Your setting matches the standard. There are only two distinct versions.');
      }
      function refresh(){
        const busy=!!task||committing;
        title.textContent=description(val())+(val()===hint.amount?' · suggested':'');
        readA.textContent=before?text(before):'Original measurements';
        readB.textContent=after?text(after):'Proposed measurements';
        first.disabled=second.disabled=slider.disabled=busy;
        mode.disabled=busy||!!trial;
        for(const b of switcher.children)b.disabled=busy;
        if(scope)scope.disabled=busy;
        cancel.disabled=committing;
        reject.disabled=accept.disabled=busy||!before||!after;
        if(trial){
          reject.hidden=trial.pick!=='original';
          accept.hidden=!trial.pick||trial.pick==='original';
          for(const c of trial.cards){
            c.play.disabled=busy||!!trial.pick;
            c.pick.disabled=busy||!complete()||!!trial.pick;
          }
        }
      }
      slider.oninput=()=>{after=null;status.textContent='Play B again to hear the new setting.';refresh();};
      mode.onchange=()=>{before=after=null;status.textContent='Compare both versions in this mode.';refresh();};
      async function listen(corrected,key){
        if(task||committing||closed||trial?.pick)return;
        const ctrl=task=new AbortController();refresh();
        const n=key?values[key]:corrected?val():0;
        status.textContent=key?'Playing passage…':corrected?'Playing correction…':'Playing original…';
        try{
          verify();
          let reading;
          if(live){
            const position=r.getPosition();
            const release=r.inspectionEdit(corrected&&!effect?lanes(n):[],mode.value==='solo'?row.id:0);
            try{
              if(effect&&corrected){
                r.ensureAudioGraph();
                r.engineeringEffect(effect.plan,effect.value(n));
              }
              reading=await whole.pass(span.from/1000,(span.to-span.from)/1000,[],stamp,ctrl.signal,
                t=>{status.textContent='Listening · '+t;},null,measure);
            }finally{
              try{if(effect&&corrected)r.engineeringEffect(effect.plan,null);}
              finally{release();}
              if(engine.canInspect()&&!r.isPlaying())await r.seekTo(position);
            }
          }else{
            ctx??=new AudioContext();await ctx.resume();ctrl.signal.throwIfAborted();
            const buf=masterPass(ctx,original,event,span,n);
            reading=measure(buf);await play(ctx,buf,ctrl.signal);
          }
          ctrl.signal.throwIfAborted();verify();
          if(key){
            trial.readings[key]=reading;
            trial.cards.find(c=>c.key===key).info.textContent=trial.blind?'Played':(values[key]?description(values[key])+' · ':'')+text(reading);
            status.textContent=complete()?'Choose the version you prefer.':'Play each remaining version.';
          }else{
            if(corrected)after=reading;else before=reading;
            status.textContent=after&&before?'Choose the version you prefer.':'Play the other version to compare.';
          }
        }catch(e){status.textContent=e.message;}
        finally{task=null;refresh();}
      }
      async function decide(keep){
        if(committing||task||!before||!after)return;
        committing=true;refresh();
        let result='',fingerprint='';
        try{
          verify();
          if(id){
            const check=await proposal(id,source,marker,signal,options);
            if(check.stamp!==hint.stamp)throw Error('Your preferences changed. Close and compare again.');
            verify();
          }
          if(!keep){
            if(live){
              if(effect)r.engineeringEffect(effect.plan,effect.value(val()),true,nonce);
              else r.inspectionEdit(lanes(val()),0,nonce);
              result='Correction applied. Use Undo to restore the mix.';
            }else{
              const bytes=wav(original,event,span,val());
              fingerprint=await engine.hex(bytes);verify();
              url=URL.createObjectURL(new Blob([bytes],{type:'audio/wav'}));
              result='WAV copy ready. Original unchanged.';
            }
          }else result='Original kept.';
          if(id){
            try{
              const receipt=api('correction_review',{...contextOf(id,source,marker),...options,...span,nonce,before,after,
                trial:trial?{blind:trial.blind,standard:trial.readings.standard,personal:trial.readings.personal}:undefined,
                mode:mode.value,scope:scope.value,choice:keep?'reject':val()===hint.amount?'accept':'adjust',
                amount:val(),stamp:hint.stamp,wav:fingerprint});
              if(!keep&&live)linked.set(nonce,{receipt,pending:Promise.resolve()});
              await receipt;
              result+=' Choice saved.';
            }catch(e){linked.delete(nonce);result+=' Could not confirm choice. '+e.message;}
          }
          committing=false;
          if(!url||signal.aborted){close(result);return;}
          actions.replaceChildren();
          const download=add(actions,'a','Download WAV copy','vi-primary');
          download.href=url;download.download='VP3-passage-correction.wav';
          button(actions,'Discard local copy',()=>close('Local WAV copy discarded. Original unchanged.'));
          cancel.disabled=false;status.textContent=result;download.focus();
        }catch(e){committing=false;if(signal.aborted)close();else{refresh();status.textContent=e.message;}}
      }
      refresh();box.showModal();
      try{return await completion;}finally{signal.removeEventListener('abort',abort);}
    }
    return {proposal,compare,scopes,text};
  }
  const api={attach,measure,range,baseline,supported,changeLane,wav,masterPass};
  if(typeof module==='object')module.exports=api;
  else window.VP3Corrections=Object.freeze(api);
})();
