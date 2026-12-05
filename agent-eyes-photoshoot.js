(() => {
  'use strict';
  const endpoint = document.currentScript?.dataset.cameraApi;
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  function mount({adapter, source, snapshot, start, stop, preview, active, launch, closeEyes}) {
    const drawer = document.createElement('aside');
    drawer.className = 'vp3-photo-drawer';
    drawer.hidden = true;
    drawer.setAttribute('aria-label', 'Agent Eyes photoshoot');
    drawer.innerHTML = `<header><h2>Photoshoot</h2><button data-close aria-label="Close photoshoot">×</button></header>
      <div class="vp3-eyes-camera"><video muted autoplay playsinline aria-label="Live camera preview"></video></div>
      <p data-status role="status" aria-live="polite">Camera ready.</p>
      <label>What would you like feedback on?<input data-question maxlength="400" placeholder="How do I look today?"></label>
      <p class="vp3-photo-note">The AI reviews each shot. You choose which photos to keep.</p>
      <div class="vp3-photo-actions"><button data-shutter>Take photo</button><button data-guided>Guided photoshoot</button><button data-cancel hidden>Cancel shot</button></div>
      <section data-series hidden aria-label="Guided photoshoot"><div data-strip aria-label="Shots"></div>
        <div class="vp3-photo-actions"><button data-retake>Retake selected</button><button data-compare>Compare shots</button><button data-finish>Finish shoot</button></div>
      </section>
      <section data-review hidden><img alt="Last photo"><div class="vp3-photo-actions"><button data-download>Download photo</button><button data-remember>Compare this session</button><button data-keep hidden>Remember on this device</button><button data-account-save hidden>Remember on my VP3 account</button></div></section>
      <section data-feedback hidden aria-label="Photographer feedback"><div class="vp3-photo-actions"><button data-useful aria-pressed="false">Useful</button><button data-less aria-pressed="false">Less of this</button></div>
      <label>Preference for future shoots<input data-note maxlength="400" placeholder="Focus on lighting"></label><button data-learn>Remember this preference</button></section>
      <button data-forget hidden>Forget local comparison</button>
      <div data-accounts></div>
      <details><summary>Photographer settings</summary>
      <label>Proactive photos<select data-mode><option value="off">Manual only</option><option value="ask">Ask before each photo</option><option value="occasional">Allow occasional photos</option></select></label>
      <label>Minimum time between camera decisions<select data-minutes><option value="15">15 minutes</option><option value="30">30 minutes</option><option value="60">1 hour</option><option value="120">2 hours</option></select></label>
      <label>When should the agent speak?<textarea data-preference maxlength="400" placeholder="Mention changes. Give advice only when I ask."></textarea></label>
      <p>Photos go to your configured AI provider. Occasional photos apply to the person currently in view. An unrecognized person’s permission lasts for this camera visit. Proactive modes use Initiative in this Chat. An account look is available to this person in this private Chat across your signed-in devices. A selected session or device comparison takes priority for that shot.</p>
      <button data-save>Save camera preferences</button></details><button data-stop>Stop camera</button>`;
    document.body.append(drawer);
    const find = name => drawer.querySelector('[data-' + name + ']');
    const video = drawer.querySelector('video');
    const status = text => { find('status').textContent = text; };
    const deviceKey = 'vp3:photoshoot:device:' + adapter.ownerKey;
    let device;
    try {
      device = localStorage.getItem(deviceKey) || crypto.randomUUID();
      localStorage.setItem(deviceKey, device);
    } catch { device = crypto.randomUUID(); }
    let op = null, settings = null, loadedFor = '', epoch = 0, last = null, comparison = null;
    let previousVisit='', invited = false, openedCamera = false, nextCheck = 0, probing = false, returnTo = null;
    const context = () => window.VP3ParticipantContinuity?.selectedContext?.() ? null : adapter.liveSensoryContext();
    const scope = c => c ? [c.owner_user_id, c.agent_id, c.conversation_id].join(':') : '';
    const referenceKey = key => 'vp3:photoshoot:comparison:'+key;
    const sync = c => {
      if (scope(context()) === scope(c)) return window.STONEFELLOW_CHAT_CONTINUITY_V87?.syncConversation?.(c.conversation_id);
    };
    async function request(c, action, args = {}, signal) {
      const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', signal,
        headers:{'Content-Type':'application/json'}, body:JSON.stringify({...args, ...c, device, action, csrf:window.VP3_ORB_CONFIG.csrf})});
      const data = await response.json();
      if (!response.ok || !data.ok) {
        if(response.status===409 && action!=='cancel')loadedFor='';
        throw Error(data.error || 'Camera service unavailable.');
      }
      return data;
    }
    function photoIcon(value) {
      const ball = document.querySelector('.vp3-orb-ball');
      if (!ball) return;
      ball.closest('.vp3-orb-root')?.classList.toggle('vp3-orb-shooting',value);
      let icon = ball.querySelector('.vp3-photo-icon');
      if (value && !icon) {
        icon = document.createElement('span'); icon.className = 'vp3-photo-icon';
        icon.textContent = '📷'; icon.setAttribute('role','img'); icon.setAttribute('aria-label','Taking a photo');
        ball.append(icon);
      } else if (!value) icon?.remove();
    }
    let accountLooks=[];
    function renderLooks(looks) {
      accountLooks=Array.isArray(looks)?looks:[];
      const row=find('accounts');row.replaceChildren();
      for(const look of accountLooks.filter(item=>item.saved)){
        const button=document.createElement('button');button.type='button';
        button.textContent='Forget account look for '+look.name;
        button.onclick=handle(()=>changeLook(look.subject,false));row.append(button);
      }
    }
    async function changeLook(subject,save) {
      const c=context(),key=scope(c),selected=last;
      if(!c||!settings||!subject?.startsWith('profile:'))throw Error('Open the same participant’s private Chat.');
      if(save&&(!selected||selected.scope!==key||selected.subject!==subject||source()?.subject!==subject))
        throw Error('Keep the same recognized participant in view before saving a reference.');
      const existing=accountLooks.find(x=>x.subject===subject);
      try {
        const result=await request(c,save?'remember_account':'forget_account',{revision:settings.revision,subject,
          expected_look:existing?.revision||'',...(save?{image:selected.image}:{})});
        if(scope(context())!==key)return;
        renderLooks(result.looks);
        status(save?'Look saved to your account for this participant and Chat.':'Account look forgotten across your devices.');
      } catch(error) {
        if(scope(context())===key){loadedFor='';await load(c);}
        throw error;
      }
    }
    let series=null, resultId=0;
    function showResult(id=0) {
      resultId=id;
      find('feedback').hidden=!id;
      find('note').value='';
      for(const vote of ['useful','less'])find(vote).setAttribute('aria-pressed','false');
    }
    function displayShot(shot) {
      last=shot;
      drawer.querySelector('[data-review] img').src=shot.image;
      find('review').hidden=false;
      find('keep').hidden=find('account-save').hidden=!shot.subject.startsWith('profile:');
    }
    function renderSeries() {
      const strip=find('strip');
      strip.replaceChildren();
      find('series').hidden=!series;
      if(!series)return;
      series.shots.forEach((shot,i)=>{
        const button=document.createElement('button'), img=document.createElement('img');
        button.type='button';img.src=shot.image;img.alt='';
        button.append(img,document.createTextNode('Shot '+(i+1)));
        button.setAttribute('aria-pressed',String(i===series.selected));button.disabled=!!op;
        button.onclick=()=>{series.selected=i;displayShot(shot);renderSeries();};
        strip.append(button);
      });
    }
    function initializeSeries(goal) {
      clearPhoto();
      find('question').value=goal.slice(0,400);
      series={shots:[],selected:0,binding:null,goal:'',done:false};
      controls();
    }
    async function startSeries(goal) {
      if(op||series&&!series.done)return;
      await open(goal);
      if(drawer.hidden||!context()||!settings||op)return;
      initializeSeries(goal||find('question').value);
      status('Choose one goal, then take your first shot.');
      find('question').focus();
    }
    function matchesSeries(src) {
      const bind=series?.binding;
      return !bind||(src&&src.visit===bind.visit&&src.subject===bind.subject&&scope(context())===bind.scope);
    }
    function controls() {
      find('shutter').disabled = !!op && !invited;
      find('shutter').textContent = invited ? 'Allow this photo' : 'Take photo';
      find('cancel').hidden = !op;
      find('save').disabled = !settings;
      const count=series?.shots.length||0;
      find('question').readOnly=!!series?.binding;
      find('shutter').hidden=!!series&&(count>=3||series.done);
      if(series)find('shutter').textContent=count?'Take next shot':'Take first shot';
      if(invited&&op?.guidedGoal)find('shutter').textContent='Start guided shoot';
      find('guided').hidden=!!op||!!series&&!series.done;
      find('guided').textContent=series?.done?'New guided shoot':'Guided photoshoot';
      find('retake').disabled=find('finish').disabled=!!op||!count||series?.done;
      find('compare').disabled=!!op||count<2||series?.done;
      renderSeries();
    }
    function finish(run) {
      if (op !== run) return;
      op = null; invited = false; photoIcon(false); controls();
    }
    function cancel() {
      const run = op;
      if (run) {
        run.controller.abort(); finish(run);
        void request(run.ctx,'cancel',{ticket:run.ticket, revision:run.rev}).catch(()=>{});
      }
      status('Shot cancelled.');
    }
    function clearPhoto() {
      series=null;showResult();controls();
      last = null; find('review').hidden = true;
      drawer.querySelector('[data-review] img').removeAttribute('src');
    }
    function hide() {
      epoch++; cancel(); clearPhoto();
      drawer.hidden = true; video.srcObject = null;
      if (openedCamera) { openedCamera = false; void stop(); }
      if (returnTo?.isConnected) returnTo.focus();
    }
    function reset() {
      hide(); renderLooks([]); comparison = null; find('forget').hidden = true; settings = null; loadedFor = ''; nextCheck = 0;
    }
    function show() {
      if (drawer.hidden) { returnTo = document.activeElement; closeEyes(); drawer.hidden = false; find('close').focus(); }
      if (video.srcObject !== preview()) video.srcObject = preview();
      if (video.srcObject) void video.play().catch(()=>{});
      controls();
    }
    async function load(c) {
      const key = scope(c), generation = epoch;
      if (settings && key === loadedFor) return settings;
      const s = await request(c,'state');
      if (epoch !== generation || key !== scope(context())) throw Error('Chat changed.');
      settings = s; loadedFor = key; renderLooks(s.looks);
      if (!comparison || comparison.scope!==key) {
        try {
          const saved=JSON.parse(localStorage.getItem(referenceKey(key))||'null');
          if(saved?.scope===key && /^profile:[1-9]\d*:[a-f0-9]{32}$/.test(saved.subject) && saved.image?.startsWith('data:image/jpeg;base64,'))comparison=saved;
        } catch {}
      }
      find('forget').hidden=!comparison;
      find('mode').value = s.mode; find('minutes').value = String(s.minutes); find('preference').value = s.preference;
      controls(); return s;
    }
    async function open(question, shootNow = false) {
      const c = context();
      show();
      if (!c) { status('Open a saved private Agent Chat to start a photoshoot.'); return; }
      if (op) return;
      if(series?.done&&shootNow)clearPhoto();
      const generation = epoch;
      if (question&&!series?.binding) find('question').value = question;
      await load(c);
      if (!active()) {
        openedCamera = true; status('Starting Agent Eyes…'); await start();
      }
      if (epoch !== generation || scope(c) !== scope(context())) return;
      show();
      status(preview() ? 'Frame one person in the preview.' : 'Camera unavailable. Check Agent Eyes or try again.');
      if (shootNow && preview()) {
        for (let i=0;i<15 && !source() && generation===epoch;i++) await wait(200);
        if (generation===epoch) await manual();
      }
    }
    function begin(c, auto) {
      if (op || !settings) throw Error('Finish the current shot first.');
      const run = {ctx:c, rev:settings.revision, ticket:crypto.randomUUID(), controller:new AbortController(),
        visit:source()?.visit, subject:source()?.subject, auto};
      op = run; controls(); return run;
    }
    function verify(run, needSubject = true) {
      const now = source();
      if (op !== run || scope(run.ctx) !== scope(context()) || settings?.revision !== run.rev ||
          (needSubject && (!now || now.visit !== run.visit || now.subject !== run.subject)))
        throw Error('Shot stopped because the person, camera or Chat changed.');
      if(run.guided&&!matchesSeries(now))throw Error('The person in this shoot changed. Start a new shoot.');
      if (run.auto && !invited && adapter.busy()) throw Error('Chat is busy. Shot skipped.');
      return now;
    }
    const call = (r,a,body={}) => request(r.ctx,a,{...body, revision:r.rev,ticket:r.ticket,hour:new Date().getHours()},r.controller.signal);
    function fail(run,e) {
      if (op !== run) return;
      cancel(); status(e.message || 'Shot stopped.');
    }
    async function evaluateSeries(run,stage) {
      verify(run);
      const answer=await call(run,'analyze',{guided:stage,shots:series.shots.map(s=>s.image),
        question:series.goal,subject:run.subject});
      verify(run);
      if(stage==='finish'){
        if(answer.action!=='reply')throw Error('The final selection could not be reviewed. Try again.');
        const post=await call(run,'publish');verify(run);
        series.done=true;showResult(post.message_id);
        await sync(run.ctx);verify(run);
      }
      if(Number.isInteger(answer.best_shot)&&series.shots[answer.best_shot-1]){
        series.selected=answer.best_shot-1;displayShot(series.shots[series.selected]);
      }
      const hint=answer.next==='finish'&&stage!=='finish'?' You can finish this shoot now.':'';
      status(answer.message+hint);finish(run);
    }
    async function reviewSeries(stage) {
      if(!series||series.done||!series.shots.length||op)return;
      if(!matchesSeries(source()))throw Error('Return to the same camera visit before comparing shots.');
      const run=begin(context(),false);run.guided=true;
      try{verify(run);await call(run,'manual');await evaluateSeries(run,stage);}
      catch(error){fail(run,error);}
    }
    async function capture(run) {
      show(); photoIcon(true);
      for (let count = 3; count > 0; count--) {
        verify(run); status('Taking photo in ' + count + '…'); await wait(1000);
      }
      const src = verify(run);
      const frame = await snapshot(src); verify(run);
      const canvas = document.createElement('canvas'), ratio = Math.min(1, 800 / Math.max(frame.width, frame.height));
      canvas.width = Math.round(frame.width * ratio); canvas.height = Math.round(frame.height * ratio);
      canvas.getContext('2d').drawImage(frame,0,0,canvas.width,canvas.height);
      const image = canvas.toDataURL('image/jpeg',0.8);
      photoIcon(false); status('Photo taken. Looking at the image…');
      const shot={image,subject:src.subject,scope:scope(run.ctx)};
      displayShot(shot);showResult();
      if(run.guided){
        const index=run.replace??series.shots.length;
        series.shots[index]=shot;series.selected=index;controls();
        await evaluateSeries(run,'coach');return;
      }
      const reference = comparison?.subject === src.subject && comparison.scope === scope(run.ctx) ? comparison.image : '';
      const answer = await call(run,'analyze',{image, reference, baseline_subject:reference && src.subject.startsWith('profile:') ? src.subject : '', account_subject:!reference && src.subject.startsWith('profile:')?src.subject:'', question:run.auto ? '' : find('question').value.trim()});
      verify(run);
      if (answer.action === 'reply') {
        const post=await call(run,'publish'); verify(run);showResult(post.message_id); status(answer.message); await sync(run.ctx);
      } else status('Photo checked. The agent chose to stay quiet.');
      finish(run);
    }
    async function manual(replace=null) {
      const c = context();
      if (!c) throw Error('Open a saved private Chat.');
      if (!preview()) { await open('',true); return; }
      if (!source()) throw Error('Wait for one person to be clearly in view, then take the photo.');
      if(invited&&op.guidedGoal)initializeSeries(op.guidedGoal);
      if(series){
        if(series.done)throw Error('Start a new guided shoot first.');
        const src=source();
        if(!matchesSeries(src)){clearPhoto();throw Error('The camera visit changed. Start a new shoot.');}
        if(replace===null&&series.shots.length>=3)throw Error('Compare, finish, or retake a shot.');
        const goal=find('question').value.trim();
        if(!goal){find('question').focus();throw Error('Enter a goal for this shoot.');}
        series.goal=goal;series.binding={scope:scope(c),subject:src.subject,visit:src.visit};
      }
      const run = invited ? op : begin(c,false);
      run.guided=!!series;run.replace=replace;
      try {
        verify(run); await call(run,invited?'approve':'manual');
        if(run.guided)run.auto=false;
        invited = false; controls(); await capture(run);
      } catch(e) { fail(run,e); }
    }
    async function consider() {
      const c = context(), src = source();
      if (probing || !c || !src || op || !drawer.hidden || adapter.busy() || Date.now()<nextCheck) return;
      probing = true; nextCheck = Date.now()+20000;
      try {
        const s = await load(c);
        if (s.mode==='off' || (s.mode==='occasional' && s.subject!==src.subject) || op || !drawer.hidden) return;
        const run = begin(c,true);
        try {
          verify(run); const plan = await call(run,'plan',{opportunity:previousVisit===src.visit?'ongoing camera visit':'first eligible glance this visit'}); previousVisit=src.visit; verify(run);
          if (plan.action==='invitation'||plan.action==='guided_invite') {
            run.guidedGoal=plan.action==='guided_invite'?plan.message:'';
            await call(run,'publish'); verify(run); invited = true; show(); status(plan.message);
            await sync(c); controls();
            setTimeout(()=>{if(op===run && invited)cancel();},115000);
          } else if (plan.action==='ready' && s.mode==='occasional' && source()?.subject===s.subject) {
            await capture(run);
          } else finish(run);
        } catch(e) { fail(run,e); }
      } catch(e) { if(!drawer.hidden)status(e.message); }
      finally { probing=false; }
    }
    async function save() {
      const c = context(); if (!c || !settings) return;
      const mode = find('mode').value, subject = source()?.subject || '';
      if(mode==='occasional' && !subject)throw Error('Frame one person before granting occasional photos.');
      cancel();
      const s = await request(c,'settings',{revision:settings.revision,mode,subject,minutes:Number(find('minutes').value),
        preference:find('preference').value.trim()});
      if(scope(c)!==scope(context()))return;
      settings=s;nextCheck=0;
      if(mode!=='off')openedCamera=false;
      status(mode==='off'?'Manual photos only.':'Preferences saved. Close this panel to allow proactive decisions while Agent Eyes is active.');controls();
    }
    const handle = fn => () => Promise.resolve().then(fn).catch(e=>status(e.message));
    launch.addEventListener('click',handle(()=>open('')));
    find('close').onclick=hide; find('cancel').onclick=cancel;
    find('stop').onclick=()=>{openedCamera=false;hide();void stop();};
    find('shutter').onclick=handle(manual); find('save').onclick=handle(save);
    find('guided').onclick=handle(()=>startSeries(find('question').value.trim()));
    find('retake').onclick=handle(()=>manual(series.selected));
    find('compare').onclick=handle(()=>reviewSeries('compare'));
    find('finish').onclick=handle(()=>reviewSeries('finish'));
    async function feedback(value) {
      const c=context(), id=resultId;
      if(!c||!id||!settings)return;
      const out=await request(c,'feedback',{message_id:id,revision:settings.revision,...value});
      if(scope(context())!==scope(c)||id!==resultId)return;
      for(const vote of ['useful','less'])find(vote).setAttribute('aria-pressed',String(out.vote===vote));
      status(value.note!==undefined?(out.preference?'Preference remembered for future camera decisions in this Chat.':'Preference cleared.'):'Feedback saved for future camera decisions in this Chat.');
    }
    for(const vote of ['useful','less'])find(vote).onclick=handle(()=>feedback({vote}));
    find('learn').onclick=handle(()=>feedback({note:find('note').value.trim()}));
    find('download').onclick=()=>{if(last){const a=document.createElement('a');a.href=last.image;a.download='agent-eyes-photo.jpg';a.click();}};
    find('remember').onclick=()=>{if(last){comparison={...last};find('forget').hidden=false;status('Comparison kept for this Chat session.');}};
    function forget(key) {
      if(op)cancel();
      localStorage.removeItem(referenceKey(key));comparison=null;find('forget').hidden=true;
    }
    find('account-save').onclick=handle(()=>changeLook(last?.subject,true));
    find('keep').onclick=handle(()=>{
      if(!last||last.scope!==scope(context())||source()?.subject!==last.subject||!last.subject.startsWith('profile:'))
        throw Error('Keep the same recognized person in view to remember this look.');
      localStorage.setItem(referenceKey(last.scope),JSON.stringify(last));
      comparison={...last};find('forget').hidden=false;status('This photo will be used for comparisons with this person in this Chat until you forget it.');
    });
    find('forget').onclick=handle(()=>{forget(scope(context()));status('Comparison forgotten.');});
    for(const name of ['vp3:participant-forgotten','vp3:photographer-visual-revoked'])window.addEventListener(name,e=>{
      if(series?.binding?.subject.startsWith('profile:'+e.detail?.id+':')){cancel();clearPhoto();}
      if(comparison?.subject.startsWith('profile:'+e.detail?.id+':'))forget(comparison.scope);
    });
    window.addEventListener('storage',e=>{
      if(e.key===referenceKey(loadedFor)){cancel();comparison=null;loadedFor='';find('forget').hidden=true;}
    });
    function command(text) {
      const t=text.trim().replace(/[.!?]+$/,'').toLowerCase();
      if(invited && /^(yes|yes please|allow this photo|take it|go ahead)$/.test(t))return handle(manual);
      if(op && /^(no|no thanks|cancel (the )?(photo|shot)|stop photoshoot)$/.test(t))return cancel;
      const guided=text.trim().match(/^(?:\/photoshoot\s+guided|(?:please )?(?:start|open|begin) (?:a |the |my )?guided photo\s?shoot)(?:\s*(?::| for | to | about )\s*(.+?))?[.!?]*$/i);
      if(guided)return handle(()=>startSeries(guided[1]||''));
      if(series&&!series.done){
        if(/^(?:take (?:the |a )?(?:next |first )?(?:photo|shot)|next shot)$/.test(t))return handle(manual);
        if(/^(?:compare (?:the |my )?(?:shots|photos))$/.test(t))return handle(()=>reviewSeries('compare'));
        if(/^(?:retake (?:this |the selected )?(?:photo|shot))$/.test(t))return handle(()=>manual(series.selected));
        if(/^(?:finish (?:the |my )?(?:shoot|photoshoot))$/.test(t))return handle(()=>reviewSeries('finish'));
      }
      if(/^(?:please )?(?:open|start|begin) (?:a |the |my )?photo\s?shoot$/.test(t)||t==='/photoshoot')return handle(()=>open(''));
      if(/^(?:please |can you |could you )?(?:take|snap) (?:a |my )?(?:photo|picture)(?: of me)?(?: and (?:tell|show|check|see|analyze) .+)?$/.test(t)||/^how do i look(?: today| on camera)?$/.test(t))return handle(()=>open(text,true));
      return null;
    }
    drawer.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();hide();}});
    for(const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context'])
      window.addEventListener(event,reset);
    window.addEventListener('vp3:agent-eyes-stopped',()=>{if(op)cancel();video.srcObject=null;clearPhoto();});
    window.addEventListener('blur',()=>{if(op)cancel();if(series)clearPhoto();});
    window.addEventListener('vp3:participant-presence',()=>{
      const current=series?.binding&&source();
      if(current&&!matchesSeries(current)){cancel();clearPhoto();status('Camera visit changed. Start a new shoot.');}
    });
    document.addEventListener('visibilitychange',()=>{if(document.hidden)hide();});
    const timer=setInterval(()=>void consider(),5000);
    window.addEventListener('pagehide',()=>{clearInterval(timer);reset();},{once:true});
    return {command};
  }
  window.VP3Photographer = {mount};
})();
