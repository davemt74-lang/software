(()=>{
  'use strict';
  const endpoint=document.currentScript.dataset.endpoint;
  const recipes={headroom:'Lower gain by 1.5 dB',center:'Narrow stereo by 20%',presence:'Lift treble with a gain margin',soften:'Soften treble',neutral:'Preserve balance'};
  const messages={completed:'Analyzed',preparing:'Preparing',sending:'Awaiting result',rejected:'Astra declined this review',
    unconfirmed:'Delivery or result unconfirmed',unusable:'No usable result',not_sent:'Not sent · Check your AI allowance and service settings'};
  function add(parent,tag,text=''){
    const node=document.createElement(tag);node.textContent=text;parent.append(node);return node;
  }
  function button(parent,label,fn){
    const b=add(parent,'button',label);b.type='button';b.onclick=fn;return b;
  }
  const time=sec=>Math.round(sec*1000)/1000+'s';
  const date=seconds=>new Date(Number(seconds)*1000).toLocaleString();
  const random=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
  async function api(action,data={},body=null,signal){
    const cfg=window.STONEFELLOW_STEM_STUDIO;
    const result=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal,
      headers:{'Content-Type':body instanceof Blob?'audio/wav':'application/json','X-VP3-CSRF':cfg.csrf,
        'X-VP3-Selection':JSON.stringify({action,track:cfg.trackId,...data})},body});
    if(result.ok&&action==='download'&&result.headers.get('Content-Type')?.startsWith('audio/wav'))return result.blob();
    const json=await result.json().catch(()=>null);
    if(!result.ok||!json?.ok)throw Error(json?.error||'Studio could not confirm the request. Check history before trying again.');
    return json;
  }
  function open(comparison=null){
    if(document.querySelector('dialog.vp3-listening'))return;
    const whole=window.VP3WholeMix,r=window.STONEFELLOW_STUDIO_RUNTIME_V87;
    const state=()=>window.StonefellowStemStudioV91.getAgentState();
    const box=add(document.body,'dialog');box.className='vp3-stem-analysis vp3-trim-preview vp3-listening';
    box.setAttribute('aria-label','AI listening');box.onkeydown=e=>e.stopPropagation();
    const top=add(box,'header');add(top,'h2','AI listening');
    const close=button(top,'Close',dismiss);
    const notice=add(box,'p','Checking your settings…');notice.setAttribute('role','status');
    const controls=add(box,'section');
    const toggle=button(controls,'Allow AI listening',()=>work(async()=>{
      reset();
      const data=await api('consent',{enabled:!consent.enabled,version:consent.version});
      refresh(data);
      notice.textContent=consent.enabled?'On for your account. Each send requires your choice.':'Off. No new audio can be sent.';
    }));
    toggle.setAttribute('role','switch');toggle.setAttribute('aria-label','Allow AI listening');toggle.setAttribute('aria-checked','false');
    add(controls,'p','Only the artist owner can send a passage. Turning this on sends no audio.');
    const selection=add(box,'section');selection.hidden=true;
    const loop=state().loop;
    const source=add(add(selection,'label','Source'),'select');source.setAttribute('aria-label','Source');
    if(comparison){
      source.add(new Option('A · Original','A'));source.add(new Option('B · Selected pass','B'));
    }else source.add(new Option('Current mix','mix'));
    function numeric(label,value,min,max){
      const input=add(add(selection,'label',label),'input');input.type='number';input.min=min;input.max=max;
      input.setAttribute('aria-label',label);input.step='0.001';input.value=Number(value).toFixed(3);
      input.readOnly=!!comparison;input.oninput=reset;return input;
    }
    const start=comparison?.plan.a.from??(loop?.active?loop.start:Math.max(0,r.getPosition()));
    const end=loop?.active?loop.end:state().duration;
    const from=numeric('Start (seconds)',start,loop?.active?loop.start:0,end);
    const length=numeric('Length (seconds)',comparison?comparison.n/48000:Math.max(0,Math.min(15,end-start)),.4,30);
    source.onchange=reset;
    add(selection,'p',comparison?'Select one version. Only that version goes to Astra.':'Choose up to 30 seconds inside the loop or song. Preparing plays this passage locally.');
    const capture=button(selection,'Prepare passage',()=>work(prepare));
    const preview=add(selection,'article');preview.hidden=true;
    const label=add(preview,'h3'),player=add(preview,'audio');player.controls=true;player.preload='metadata';
    add(preview,'p','OpenAI receives this audio, including audible words, and a fixed listening prompt. No title, original files, chat or preferences. API usage applies. OpenAI may retain safety logs.');
    add(preview,'p','VP3 keeps the passage details, fingerprint and private review. Admin Soundbase records usage and sound traits. Audio is saved in VP3 only if you create a reference.');
    const send=button(preview,'Send to Astra',()=>work(submit));
    add(box,'h3','My reviews for this song');
    const history=add(box,'section');
    let busy=false,controller=null,consent={enabled:false,version:0},selected=null,closed=false;
    function reset(){
      if(player.src){player.pause();URL.revokeObjectURL(player.src);player.removeAttribute('src');player.load();}
      preview.hidden=true;selected=null;
      for(const b of history.querySelectorAll('[data-generate]'))b.remove();
    }
    function dismiss(){
      if(closed)return;
      closed=true;controller?.abort();reset();box.close();box.remove();
      document.removeEventListener('visibilitychange',hide);
      window.removeEventListener('pagehide',dismiss);
    }
    function hide(){if(document.hidden)dismiss();}
    box.oncancel=e=>{e.preventDefault();dismiss();};
    window.addEventListener('pagehide',dismiss);document.addEventListener('visibilitychange',hide);
    async function work(fn){
      if(busy||closed)return;
      busy=true;controls.inert=selection.inert=history.inert=true;
      try{await fn();}
      catch(e){
        if(!closed){
          notice.textContent=e.message;box.scrollTop=0;
          if(selected?.sent&&!selected.review)await api('history').then(refresh).catch(()=>{});
        }
      }finally{
        busy=false;controller=null;controls.inert=selection.inert=history.inert=false;
        close.textContent='Close';
      }
    }
    function current(){
      if(!whole.safe()||state().clips.some(c=>c.kind==='library')||state().stems.some(s=>s.is_library_sample))
        throw Error('Load all owned stems and remove library clips before reviewing.');
      if(comparison&&!comparison.valid())throw Error('Comparison changed. Refine again.');
    }
    async function prepare(){
      reset();current();
      const first=from.valueAsNumber,seconds=length.valueAsNumber;
      if(!comparison&&(!from.checkValidity()||!length.checkValidity()||!Number.isFinite(first+seconds)||first+seconds>end+.001))
        throw Error('Choose 0.4 to 30 seconds within the loop or song.');
      const stamp=whole.key(),variant=source.value;
      controller=new AbortController();close.textContent='Cancel';
      const signal=controller.signal;
      // Resume while the Prepare tap still qualifies as a user gesture on iOS.
      if(!comparison){
        r.ensureAudioGraph();
        const ctx=r.getContext();
        if(ctx?.state==='suspended')await ctx.resume();
        signal.throwIfAborted();
      }
      const loaded=state().media_health.loader.stems.map(({id,state,version})=>({id,state,version}));
      const {revision}=await api('prepare',{},JSON.stringify(loaded),signal);
      signal.throwIfAborted();
      let buffer;
      if(comparison)buffer=comparison.clips[variant.toLowerCase()];
      else await whole.pass(first,seconds,[],stamp,signal,t=>{notice.textContent=t;},b=>{buffer=b;});
      signal.throwIfAborted();current();
      if(!whole.current({mixKey:stamp}))throw Error('The mix changed. Prepare the passage again.');
      const frames=Math.min(comparison?.n??Math.floor(seconds*48000),buffer.length,1440000);
      if(frames<19200||buffer.sampleRate!==48000)throw Error('Select a longer passage.');
      const peak=Array.from({length:2},(_,c)=>{
        const samples=buffer.getChannelData(c);let max=0;
        for(let i=0;i<frames;i++)max=Math.max(max,Math.abs(samples[i]));return max;
      });
      const wav=window.VP3StemRefinement.wav([buffer],[1/Math.max(1,...peak)],frames);
      selected={stamp,wav,meta:{request:random(),revision,variant,version:consent.version,from_ms:Math.round(first*1000)}};
      label.textContent=source.selectedOptions[0].text+' · '+time(first)+' – '+time(first+frames/48000);
      player.src=URL.createObjectURL(wav);send.disabled=false;preview.hidden=false;
      notice.textContent='Ready to preview. Nothing sent.';preview.scrollIntoView({block:'nearest'});
    }
    async function submit(){
      current();
      if(!selected||selected.sent||!consent.enabled||!whole.current({mixKey:selected.stamp}))throw Error('Prepare a fresh passage before sending.');
      player.pause();selected.sent=true;send.disabled=true;
      notice.textContent='Waiting for Astra. Closing will not recall a sent passage.';box.scrollTop=0;
      const data=await api('submit',{...selected.meta,confirmed:true},selected.wav);
      if(closed)return;
      selected.review=Number(data.review);refresh(data);
      notice.textContent=messages[data.reviews.find(row=>Number(row.id)===selected?.review)?.state]||'Check your review history.';
      history.scrollIntoView({block:'nearest'});
    }
    function refresh(data){
      if(closed)return;
      if(data.consent.version!==consent.version)reset();
      consent=data.consent;toggle.disabled=false;
      toggle.textContent='Allow AI listening · '+(consent.enabled?'On':'Off');
      toggle.setAttribute('aria-checked',String(consent.enabled));selection.hidden=!consent.enabled;
      history.replaceChildren();
      if(!data.reviews.length)add(history,'p','No passages sent for this song.');
      for(const row of data.reviews){
        const article=add(history,'article'),id=Number(row.id);
        add(article,'h3','#'+id+' · '+row.variant+' · '+time(row.from_ms/1000)+' – '+time(row.from_ms/1000+row.frames/48000));
        add(article,'p',date(row.created_at)+' · '+row.model+' · '+(messages[row.state]||'Unknown'));
        if(row.assessment){
          add(article,'p',[row.family,row.energy+' energy',row.concern].join(' · '));
          add(article,'p',row.assessment);
        }
        const details=add(article,'details');add(details,'summary','Usage receipt');
        add(details,'p','Input SHA-256 · '+row.input_sha256);
        if(row.sent_at)add(details,'p','Dispatch · '+date(row.sent_at));
        if(row.recipe)add(details,'p','Astra suggestion · '+recipes[row.recipe]);
        if(row.asset_id){
          add(details,'p','WAV '+row.asset_id+' · '+date(row.made_at));
          add(details,'p','Output SHA-256 · '+row.output_sha256);
          if(row.learned_from)add(details,'p','Used your feedback from review #'+row.learned_from);
          if(row.removed_at){add(article,'p','Reference removed · '+date(row.removed_at));continue;}
          add(article,'p','Saved reference · '+recipes[row.applied]);
          const actions=add(article,'div');
          button(actions,'Download WAV',()=>work(async()=>{
            const blob=await api('download',{asset:row.asset_id});
            if(closed)return;
            const link=document.createElement('a');link.href=URL.createObjectURL(blob);link.download='VP3-reference-'+row.asset_id+'.wav';link.click();
            setTimeout(()=>URL.revokeObjectURL(link.href),30000);
          }));
          button(actions,'Remove WAV',()=>work(async()=>{
            if(confirm('Remove this reference and its preference? The usage receipt remains.'))refresh(await api('remove',{asset:row.asset_id}));
          }));
          add(article,'p',row.paused_at?'Learning paused in My Soundbase. Choosing a new vote replaces the paused preference.':
            'Guide your future VP3 references for this sound and mix concern. This feedback stays in VP3.');
          const votes=add(article,'div');
          for(const [v,text] of [[1,'Prefer'],[-1,'Avoid'],[0,'Forget']]){
            const b=button(votes,text,()=>work(async()=>refresh(await api('vote',{asset:row.asset_id,vote:v}))));
            b.setAttribute('aria-pressed',String(Number(row.feedback)===v));
          }
        }else if(row.plan&&selected?.review===id){
          const plan=row.plan;
          const why=add(article,'details');add(why,'summary','Why this treatment?');
          add(why,'p','Astra suggested “'+recipes[row.recipe]+'”. '+(plan.learned_from?
            'For '+row.family+' and '+row.concern+', VP3 used your latest matching feedback on review #'+plan.learned_from+'.':
            'No past preference changed the recommendation.'));
          add(article,'p',recipes[plan.recipe]+(plan.learned_from?' · Based on your feedback on #'+plan.learned_from:''));
          add(article,'p','Save a private WAV of this passage in VP3. Your mix stays unchanged. No further call to Astra.');
          button(article,'Create reference WAV',()=>work(async()=>{
            if(selected?.review!==id)throw Error('Passage expired.');
            refresh(await api('generate',{review:id,plan},selected.wav));
          })).dataset.generate='';
        }
      }
      const page=before=>work(async()=>{refresh(await api('history',{before}));history.scrollIntoView({block:'start'});});
      if(data.more)button(history,'Older reviews',()=>page(Number(data.reviews.at(-1).id)));
      button(history,'Refresh latest',()=>page(0));
    }
    toggle.disabled=true;box.showModal();
    void work(async()=>{refresh(await api('history'));notice.textContent='';});
  }
  window.VP3StemListening=Object.freeze({open});
})();
