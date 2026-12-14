(()=>{
  'use strict';
  const cfg=window.STONEFELLOW_STEM_STUDIO,assets=document.currentScript.dataset;
  const audio=window.VP3InspectionAudio,whole=window.VP3WholeMix;
  if(!cfg||!audio||!assets.revision||!assets.endpoint)return;
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const names=['Open','Balanced','Forward'],bands=['Bass','Low mids','Mids','Presence','Air'];
  const modes=[['monitors','Studio monitors'],['phone','Phone speaker'],['car','Car speakers'],['earbuds','Earbuds'],['mono','Mono']];
  const goals=[['natural','Preserve dynamics'],['vocal','Bring vocals forward'],['impact','More impact']];
  const fmt=s=>Math.floor(s/60)+':'+String(Math.floor(s%60)).padStart(2,'0')+'.'+Math.floor(s*10)%10;
  const signed=n=>(n>0?'+':'')+n;
  function add(parent,tag,text='',cls=''){
    const node=document.createElement(tag);node.className=cls;node.textContent=text;parent.append(node);return node;
  }
  function button(p,text,fn,cls=''){
    const b=add(p,'button',text,cls);b.type='button';b.onclick=fn;return b;
  }
  function select(p,name,options){
    const label=add(p,'label',name),s=add(label,'select');s.setAttribute('aria-label',name);
    for(const [key,title] of options)s.add(new Option(title,key));
    return s;
  }
  function tick(p,name){
    const label=add(p,'label','','sm-check'),el=add(label,'input');el.type='checkbox';el.autocomplete='off';add(label,'span',name);return el;
  }
  function download(p,url,label,file){
    const a=add(p,'a',label,'sm-download');a.href=url;a.download=file;return a;
  }
  async function call(action,fields,signal,block){
    const data={action,track:cfg.trackId,revision:assets.revision,...fields};
    const headers={'Content-Type':block?'application/octet-stream':'application/json','X-VP3-CSRF':cfg.csrf};
    if(block)headers['X-VP3-Block']=JSON.stringify(data);
    const r=await fetch(assets.endpoint,{method:'POST',credentials:'same-origin',redirect:'error',mode:'same-origin',
      cache:'no-store',headers,signal,body:block||JSON.stringify(data)});
    const result=await r.json().catch(()=>null);
    if(!r.ok||!result?.ok)throw Error(result?.error||'Studio could not confirm this request. Check your connection and refresh reviews.');
    return result;
  }
  function planes(buffer){
    if(buffer.numberOfChannels>2||buffer.sampleRate!==48000||buffer.length<19200||buffer.length>17280000)
      throw Error('Choose 0.4 seconds to six minutes of mono or stereo audio.');
    return Array.from({length:buffer.numberOfChannels},(_,i)=>buffer.getChannelData(i).slice(0,buffer.length));
  }
  async function decode(blob,signal){
    if(!blob||blob.size>128*1024*1024)throw Error('Choose a reference under 128 MiB.');
    const seconds=await audio.durationOf(blob,signal);
    if(seconds>360.1||seconds<.4)throw Error('Choose 0.4 seconds to six minutes of audio.');
    const bytes=await blob.arrayBuffer(),hash=await audio.hex(bytes);
    signal.throwIfAborted();
    const b=await new OfflineAudioContext(2,1,48000).decodeAudioData(bytes);
    if(b.duration<seconds*.98-.1)throw Error('Audio ended early. Check the file.');
    return {hash,audio:planes(b)};
  }
  function open(message='',draft=null){
    if(document.querySelector('dialog.sm-studio[open]'))return;
    const root=add(document.body,'dialog','','vp3-inspect sm-studio');
    root.dataset.localInspection='';root.setAttribute('aria-label','Master and review');
    root.onkeydown=e=>e.stopPropagation();
    const head=add(root,'header'),title=add(head,'div');
    add(title,'small','VP3 STUDIO  /  PRIVATE');add(title,'h2','Master & review');
    const close=button(head,'Close',end);
    const status=add(root,'p','','sm-status');status.role='status';
    const main=add(root,'div'),tabs=add(main,'div','','sm-tabs');
    const panels=[],buttons=['Plan','Listen','Phone','Export',...(window.VP3Revisions?['Revisions']:[])].map((name,i)=>{
      const b=button(tabs,name,()=>show(i));panels.push(add(main,'section','','sm-panel'));return b;
    });
    const [setup,listen,phone,output,revisions]=panels;
    let revisionUI;
    let worker,job=null,state,summary,stamp,sourceHash,mixKey,referenceHash='',previewURL='',downloadURL='',reportURL='',selected=1;
    let previewPlayer=null,closing=false,wasVoice=false;
    const notify=s=>{status.textContent=s;};
    function stop(){
      revisionUI?.stop();
      if(previewPlayer){previewPlayer.pause();previewPlayer.removeAttribute('src');previewPlayer.load();previewPlayer.remove();previewPlayer=null;}
      if(previewURL)URL.revokeObjectURL(previewURL);previewURL='';
    }
    function discard(){
      if(downloadURL)URL.revokeObjectURL(downloadURL);
      if(reportURL)URL.revokeObjectURL(reportURL);
      downloadURL=reportURL='';ready.replaceChildren();
    }
    function reset(){
      stop();discard();worker?.terminate();worker=null;state=null;mixKey=null;sourceHash='';
      results.replaceChildren();buttons[1].disabled=buttons[3].disabled=true;
      sendArea.hidden=true;phoneConfig.replaceChildren();notify('');
    }
    function end(){
      if(closing)return;
      closing=true;job?.abort();stop();discard();worker?.terminate();root.close();root.remove();
      document.removeEventListener('visibilitychange',hide);window.removeEventListener('pagehide',end);
    }
    function hide(){if(document.hidden)stop();}
    function activate(i){
      stop();
      panels.forEach((p,k)=>{p.hidden=k!==i;buttons[k].setAttribute('aria-pressed',String(i===k));});
      root.scrollTop=0;notify('');
    }
    function show(i){
      if(job||buttons[i].disabled)return;
      activate(i);
      if(i===2)void run(refresh);
      if(i===4)void run(s=>revisionUI.load(s));
    }
    async function run(fn){
      if(job||closing)return;
      const task=job=new AbortController();
      main.inert=true;close.textContent='Cancel';stop();notify('');
      try{await fn(task.signal);}
      catch(e){if(!closing){notify(e.message||'Unable to complete the request.');root.scrollTop=0;}}
      finally{job=null;main.inert=false;close.textContent='Close';}
    }
    function compute(data,signal){
      signal.throwIfAborted();
      if(!worker)worker=new Worker(assets.worker);
      return new Promise((resolve,reject)=>{
        const fail=()=>reject(Error('Mastering stopped. Rebuild the plan.'));
        const done=()=>{signal.removeEventListener('abort',fail);worker.onmessage=worker.onerror=null;};
        worker.onerror=()=>{done();fail();};
        worker.onmessage=e=>{done();if(e.data.error)reject(Error(e.data.error));else resolve(e.data);};
        signal.addEventListener('abort',fail,{once:true});
        worker.postMessage(data,(data.audio||[]).map(a=>a.buffer));
      });
    }
    const sources=[['master','Saved song']];
    if(cfg.stems?.some(s=>Number(s.id)>0&&!s.isEmptyRecordingTrack))sources.push(['mix','Current mix · play from start']);
    const inputs=add(setup,'div','','sm-pair'),source=select(inputs,'Full recording',sources),goal=select(inputs,'Production goal',goals);
    if(/vocal/i.test(message))goal.value='vocal';
    if(/\bmix\b/i.test(message)&&sources.length===2)source.value='mix';
    add(setup,'p','Choose a song up to six minutes long. Live capture also depends on device memory. Processing stays here, with no Astra request or project edits.','vi-note');
    const refbox=add(setup,'div','','sm-box');
    add(refbox,'strong','Reference track · optional');
    add(refbox,'p','Choose a local recording to guide tone, dynamics, stereo width and loudness. The file stays on this device.','vi-note');
    const file=add(refbox,'input');file.type='file';file.accept='audio/*';file.setAttribute('aria-label','Reference track');
    const remove=button(refbox,'Remove reference',()=>{file.value='';file.onchange();});remove.hidden=true;
    source.onchange=goal.onchange=reset;file.onchange=()=>{remove.hidden=!file.files.length;reset();};
    button(setup,'Build production plan',()=>run(buildPlan),'vi-primary');
    const results=add(setup,'div');
    async function capture(signal){
      if(source.value==='master'){
        notify('Reading the saved recording…');
        return decode(await audio.blobFor({url:assets.master},signal),signal);
      }
      const r=runtime(),clock=r.inspectionClock();
      if(!whole?.safe()||!audio.canInspect()||r.isPlaying()||clock.loop||clock.duration>360)
        throw Error('Load all stems, stop playback and looping, and use an arrangement up to six minutes.');
      const moves=[];
      if(goal.value==='vocal')for(const row of cfg.stems){
        const stem=r.getStem(Number(row.id));
        if(stem&&/^vocals?$/i.test(row.role)&&Number.isFinite(stem.trimDb)&&stem.trimDb<=10.5&&!stem.mute)
          moves.push({id:Number(row.id),before:stem.trimDb,after:stem.trimDb+1.5});
      }
      wasVoice=moves.length>0;
      mixKey=whole.key();const position=r.getPosition();
      try{
        const data=await whole.pass(0,clock.duration,moves,mixKey,signal,t=>notify('Capturing the full mix · '+t),null,planes);
        const hash=await audio.hex(new TextEncoder().encode(JSON.stringify([await audio.hex(data[0].buffer),await audio.hex(data[1].buffer)])));
        return {audio:data,hash};
      }finally{if(audio.canInspect()&&!r.isPlaying())await r.seekTo(position);}
    }
    function unchanged(){
      if(!state||mixKey&&(!whole.safe()||whole.key()!==mixKey))throw Error('The mix changed. Rebuild your plan before continuing.');
    }
    async function confirmCurrent(signal){
      unchanged();
      const latest=await call('summary',{goal:goal.value},signal);
      if(latest.profile.stamp!==stamp)throw Error('Your private preferences changed. Rebuild the plan.');
      if(!mixKey&&await audio.hex(await (await audio.blobFor({url:assets.master},signal)).arrayBuffer())!==sourceHash)
        throw Error('The saved recording changed. Reload Studio.');
      unchanged();signal.throwIfAborted();
    }
    async function buildPlan(signal){
      reset();wasVoice=false;referenceHash='';
      notify('Checking artist access and active choices…');
      summary=await call('summary',{goal:goal.value},signal);stamp=summary.profile.stamp;
      if(file.files[0]){
        notify('Measuring your reference locally…');
        const ref=await decode(file.files[0],signal);referenceHash=ref.hash;
        await compute({action:'reference',audio:ref.audio},signal);
      }
      const data=await capture(signal);sourceHash=data.hash;
      if(referenceHash===sourceHash)throw Error('Choose a reference different from this recording.');
      notify('Measuring the full song and planning three versions…');
      state=await compute({action:'plan',profile:summary.profile,goal:goal.value,audio:data.audio},signal);
      unchanged();
      buttons[1].disabled=buttons[3].disabled=false;
      selected=state.recipe.suggested;start.max=String((state.info.frames-19200)/48000);start.value='0';
      timeLabel();version.value=outVersion.value=String(selected);
      drawPlan();drawVersions();
      notify('Plan ready. Your project is unchanged.');results.scrollIntoView({block:'start'});
    }
    function drawPlan(){
      const {info:m,recipe:r,comparison}=state;
      const metrics=add(results,'div','','sm-metrics');
      for(const [label,value] of [['Length',fmt(m.duration)],['Loudness',m.lufs+' LUFS'],['Peak',m.peak+' dBFS'],['Crest',m.crest+' dB']]){
        const cell=add(metrics,'div');add(cell,'small',label);add(cell,'strong',value);
      }
      const card=add(results,'section','','sm-box');
      add(card,'h3',names[selected]+' · Suggested starting point');
      const {votes,count}=summary.profile;
      add(card,'p',votes||count?votes+' active master choices for this goal · '+count+' Soundbase level decisions.':'Based on measurements. No learned settings for this goal yet.','vi-note');
      if(goal.value==='vocal')add(card,'p',wasVoice?'Vocal trim raised 1.5 dB for this capture only.':'Presence EQ affects the entire mix. No isolated vocal lift.');
      const list=add(card,'ol');
      for(const [name,text] of r.steps){const row=add(list,'li');add(row,'strong',name);add(row,'p',text);}
      button(card,'Listen to versions',()=>show(1),'vi-primary');
      if(comparison.length){
        const details=add(results,'details','','sm-box');details.open=true;
        add(details,'summary','Reference comparison');
        add(details,'p','Difference = your song minus reference. Percentages use percentage points.','vi-note');
        const table=add(details,'table');
        const head=add(table,'tr');for(const title of ['Measure','Song','Ref.','Diff.'])add(head,'th',title);
        for(const c of comparison){
          const tr=add(table,'tr');add(tr,'th',c.name+' · '+c.unit);
          for(const x of [c.source,c.reference,signed(c.delta)])add(tr,'td',x);
        }
      }
    }
    const options=names.map((name,i)=>[i,name]);
    const listenTools=add(listen,'div','','sm-pair');
    const version=select(listenTools,'Version',[[-1,'Original'],...options]);
    const environment=select(listenTools,'Playback simulation',modes);
    const match=tick(listen,'Match loudness for listening only');match.checked=true;
    const align=add(listen,'label'),cursor=add(align,'strong');
    const start=add(align,'input');start.type='range';start.min='0';start.step='.1';start.setAttribute('aria-label','Passage start');
    function timeLabel(){cursor.textContent='Start at '+fmt(Number(start.value));}
    start.oninput=()=>{stop();timeLabel();};
    const listenButtons=add(listen,'div','','vi-row');
    const audition=full=>run(async signal=>{
      unchanged();notify('Rendering your preview…');
      const d=await compute({action:'play',index:Number(version.value),from:full?0:Number(start.value),full,match:match.checked,mode:environment.value},signal);
      unchanged();previewURL=URL.createObjectURL(new Blob([d.buffer],{type:'audio/wav'}));
      previewPlayer=add(playerHost,'audio');previewPlayer.controls=true;previewPlayer.src=previewURL;
      previewPlayer.onended=()=>notify('Playback finished. Choose another version or environment.');
      notify(version.selectedOptions[0].text+' · '+environment.selectedOptions[0].text+' · '+fmt(d.from));
      try{await previewPlayer.play();}catch{notify('Tap Play on the audio player to listen.');}
    });
    button(listenButtons,'Play 8 seconds',()=>audition(false),'vi-primary');
    button(listenButtons,'Play full song',()=>audition(true));
    const playerHost=add(listen,'div');
    add(listen,'p','Phone, car and earbud filters approximate different listening conditions. Monitors use a flat response. Simulations never affect your export.','vi-note');
    const detail=add(listen,'div');
    function drawVersions(){
      detail.replaceChildren();const v=state.recipe.options[Number(version.value)];
      if(!v){add(detail,'p',wasVoice?'Captured mix with temporary vocal lift. No mastering EQ or compression.':'Original source without mastering.');return;}
      const card=add(detail,'div','','sm-box');
      add(card,'h3',v.name+(v.recommended?' · Recommended':''));
      add(card,'p',v.target+' LUFS aim · '+v.ratio+':1 compression · '+v.ceiling+' dBTP ceiling');
      add(card,'p',v.eq.map((x,i)=>bands[i]+' '+signed(x)+' dB').join(' · '),'vi-note');
      button(card,'Check this master',()=>show(3),'vi-primary');button(card,'Review on phone',()=>show(2));
    }
    environment.onchange=match.onchange=stop;
    version.onchange=()=>{
      stop();if(Number(version.value)>=0){discard();selected=Number(version.value);outVersion.value=version.value;}
      drawVersions();
    };
    const sendArea=add(phone,'section','','sm-box');
    const phoneConfig=add(sendArea,'div');
    button(phone,'Refresh reviews',()=>run(refresh));
    const reviews=add(phone,'section');
    async function refresh(signal,offset=0){
      // Rebuild sharing controls only after the current grant check succeeds.
      // A previous selection or consent must never survive a new phone list.
      sendArea.hidden=true;phoneConfig.replaceChildren();reviews.replaceChildren();
      notify('Checking approved phones and private reviews…');
      const data=await call('summary',{goal:goal.value,offset},signal);signal.throwIfAborted();
      summary=data;drawSend();drawHistory();notify('');
      if(state&&stamp!==data.profile.stamp)notify('Learning changed. Rebuild the plan to use your latest preferences.');
    }
    function drawHistory(){
      reviews.replaceChildren();add(reviews,'h3','Private choices and feedback');
      if(!summary.offset&&!summary.reviews.length)add(reviews,'p','Phone feedback and approved WAVs will appear here.','vi-note');
      for(const r of summary.reviews){
        const card=add(reviews,'article','','sm-box'),done=r.phase==='done';
        add(card,'strong',(r.phone?'Phone review':'Desktop approval')+' · '+(done?names[r.winner]:r.phase==='open'?'Waiting for feedback':'Incomplete transfer'));
        add(card,'p',new Date(r.created_at*1000).toLocaleString()+' · '+goals.find(t=>t[0]===r.goal)?.[1]+
          (!r.current||state&&r.source_hash!==sourceHash?' · Earlier recording':''),'vi-note');
        if(r.wav_digest)add(card,'p','WAV · '+r.wav_digest.slice(0,12)+' · '+fmt(r.frames/48000),'vi-note');
        if(!done)add(card,'p','Expires '+new Date(r.expires_at*1000).toLocaleString());
        if(done&&r.phone)add(card,'p',Array.from(r.blind_order,(v,i)=>'ABC'[i]+' · '+names[v]).join(' / '));
        for(const [ordinal,note] of r.notes.entries()){
          add(card,'p',names[note.variant]+' · '+fmt(note.ms/1000)+' — '+note.text);
          if(revisions)button(card,'Add to revisions',()=>run(async signal=>{
            const saved=await call('revision_add',{parent:r.review_id,ordinal},signal);
            await revisionUI.load(signal,saved.note);
            activate(4);
          }));
          if(state&&r.current&&r.source_hash===sourceHash){
            button(card,'Go to '+fmt(note.ms/1000),()=>{
              start.value=String(note.ms/1000);timeLabel();version.value=String(note.variant);version.onchange();show(1);
            });
          }
        }
        const buttons=add(card,'div','','vi-row');
        if(done){
          const enabled=!!Number(r.learning);
          button(buttons,enabled?'Pause learning':'Learn for this song',()=>run(async signal=>{
            await call('learning',{id:r.review_id,was:enabled,enabled:!enabled},signal);await refresh(signal);
          }));
        }
        const forget=button(buttons,done?'Forget choice':'Revoke review',()=>{
          if(!forget.dataset.confirm){
            forget.dataset.confirm='yes';forget.textContent=done?'Delete choice and notes?':'Delete shared audio?';return;
          }
          void run(async signal=>{
            await call('delete',{id:r.review_id},signal);
            if(r.review_id===approvedId)discard();
            await refresh(signal);
          });
        });
      }
      const nav=add(reviews,'div','','vi-row');
      if(summary.offset)button(nav,'Newer choices',()=>run(s=>refresh(s,Math.max(0,summary.offset-20))));
      if(summary.more)button(nav,'Older choices',()=>run(s=>refresh(s,summary.offset+20)));
    }
    function drawSend(){
      phoneConfig.replaceChildren();sendArea.hidden=!state;
      if(!state)return;
      add(phoneConfig,'h3','Send a blind comparison');
      if(!summary.devices.length){
        add(phoneConfig,'p','Approve private Agent access for your connected VP3 Phone, then refresh reviews.');return;
      }
      const dest=select(phoneConfig,'Your approved phone',[['','Choose a phone'],...summary.devices.map(d=>[d.id,d.name])]);
      const clip=select(phoneConfig,'Audio to share',[['clip','8 seconds from '+fmt(+start.value)],['full','Full song · '+fmt(state.info.duration)]]);
      const usage=add(phoneConfig,'p','','vi-note');
      const agree=tick(phoneConfig,'Share these three versions privately with the selected phone.');
      const send=button(phoneConfig,'Send to phone',()=>run(sendReview),'vi-primary');
      const range=()=>{
        const from=clip.value==='full'?0:Math.min(state.info.frames-19200,Math.round(+start.value*48000));
        return {from,frames:clip.value==='full'?state.info.frames:Math.min(384000,state.info.frames-from)};
      };
      function update(){
        const {from,frames}=range();
        usage.textContent=fmt(from/48000)+' – '+fmt((from+frames)/48000)+' · '+(frames*12/1e6).toFixed(1)+' MB for all three. Audio expires in 24 hours or on feedback. Only the artist can authorize learning.';
        send.disabled=!dest.value||!agree.checked;
      }
      dest.onchange=clip.onchange=()=>{agree.checked=false;update();};agree.onchange=update;update();
      async function sendReview(signal){
        const d=summary.devices.find(d=>d.id===dest.value);if(!d||!agree.checked)return;
        notify('Verifying your song and phone…');await confirmCurrent(signal);
        const {from,frames}=range();
        const recipe=await audio.hex(new TextEncoder().encode(JSON.stringify([state.recipe.options,referenceHash,wasVoice])));
        const mix=mixKey?await audio.mixFingerprint():null;
        unchanged();
        const {id}=await call('begin',{stamp,recipe,mix,source:sourceHash,goal:goal.value,from,frames,device:d.id,binding:d.binding,approved:true},signal);
        let submitted=false;
        try{
          for(let i=0;i<3;i++){
            notify('Rendering '+names[i]+' · '+(i+1)+' of 3');
            const {buffer,checks}=await compute({action:'render',index:i},signal);
            if(checks.some(x=>x.state==='stop'))throw Error('Export integrity failed. Audio was not shared.');
            for(let offset=0,part=0;offset<frames;offset+=288000,part++){
              const data=buffer.slice(44+4*(from+offset),44+4*(from+Math.min(frames,offset+288000)));
              const digest=await audio.hex(data);
              notify('Sending '+names[i]+' · '+(part+1)+' of '+Math.ceil(frames/288000));
              const params={id,variant:i,part,digest};
              try{await call('put',params,signal,data);}
              catch(err){if(!(err instanceof TypeError)||signal.aborted)throw err;await call('put',params,signal,data);}
            }
          }
          unchanged();submitted=true;
          const sent=await call('send',{id},signal);
          await refresh(signal);
          notify('Sent to '+d.name+' · VP3 Phone → Requests. '+(sent.notice?'Notification queued.':'Open Requests to review.'));
          root.scrollTop=0;
        }catch(e){
          if(!submitted)await call('delete',{id}).catch(()=>{});
          if(submitted)throw Error(e.message+' Refresh reviews before resending.');
          throw e;
        }
      }
    }
    const outVersion=select(output,'Master to export',options);
    outVersion.onchange=()=>{discard();selected=Number(outVersion.value);version.value=outVersion.value;drawVersions();};
    add(output,'p','Check the complete WAV before approving. No preview filters are included. Your saved song and mix remain untouched.','vi-note');
    button(output,'Render and check WAV',()=>run(renderWav),'vi-primary');
    const ready=add(output,'div');let approvedId='';
    async function renderWav(signal){
      discard();notify('Rendering and checking the full WAV…');
      await confirmCurrent(signal);
      const index=selected;
      const {buffer,report,checks,change}=await compute({action:'render',index},signal);
      unchanged();const hash=await audio.hex(buffer);signal.throwIfAborted();
      const warnings=checks.filter(x=>x.state==='review').length,blocked=checks.some(x=>x.state==='stop');
      const card=add(ready,'div','','sm-box');
      add(card,'h3',blocked?'Export blocked':warnings?warnings+' items to review':'Checks passed');
      add(card,'p',names[index]+' · Output gain '+signed(change)+' dB · '+(buffer.byteLength/1e6).toFixed(2)+' MB');
      for(const item of checks){
        const line=add(card,'div','','sm-checkline');line.dataset.state=item.state;
        add(line,'strong',item.label+' · '+item.state);add(line,'span',item.value);
      }
      add(card,'p','These are technical checks. Listen before deciding whether the recording is ready.','vi-note');
      const proof={version:1,sha256:hash,source:sourceHash,reference:referenceHash||null,goal:goal.value,
        treatment:state.recipe.options[index],temporaryVocalLift:wasVoice,report,checks};
      reportURL=URL.createObjectURL(new Blob([JSON.stringify(proof,null,2)],{type:'application/json'}));
      download(card,reportURL,'Download private check report','VP3-'+names[index]+'-checks.json');
      if(blocked){notify('Choose another treatment and check it again.');return;}
      const confirm=add(ready,'div','','sm-box');
      const learn=tick(confirm,'Learn this setting for this song and goal');
      const ok=tick(confirm,'I reviewed this master and approve a separate WAV copy.');
      const accept=button(confirm,'Approve master',()=>run(async s=>{
        if(!ok.checked)return;await confirmCurrent(s);
        const receipt=await call('approve',{goal:goal.value,stamp,source:sourceHash,from:0,frames:state.info.frames,
          winner:index,wav:hash,approved:true,learn:learn.checked},s);
        approvedId=receipt.id;confirm.replaceChildren();
        downloadURL=URL.createObjectURL(new Blob([buffer],{type:'audio/wav'}));
        download(confirm,downloadURL,'Download '+names[index]+' WAV','VP3-'+names[index]+'-'+hash.slice(0,12)+'.wav');
        button(confirm,'Undo approval',()=>run(async s=>{
          await call('delete',{id:receipt.id},s);discard();notify('Approval and learning removed. Already downloaded files remain on your device.');
        }));
        notify('Approved. Download your copy below. Nothing was published.');
      }),'vi-primary');
      accept.disabled=true;ok.onchange=()=>{accept.disabled=!ok.checked;};
      button(confirm,'Discard',()=>{discard();notify('Copy discarded. Original preserved.');});
      notify('WAV verified · SHA-256 '+hash.slice(0,12)+'…');ready.scrollIntoView({block:'start'});
    }
    reset();root.oncancel=e=>{e.preventDefault();end();};
    document.addEventListener('visibilitychange',hide);window.addEventListener('pagehide',end,{once:true});
    if(revisions)revisionUI=window.VP3Revisions.attach({
      panel:revisions,root,cfg,assets,call,run,notify,add,select,button,tick,draft,compute,
      invalidate:()=>{reset();source.value='mix';},
      plan:()=>{reset();source.value='mix';show(0);}
    });
    root.showModal();show(draft&&revisionUI?4:0);
  }
  window.VP3MasterStudio={open};
})();
