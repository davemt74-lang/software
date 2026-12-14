(() => {
  'use strict';
  const cfg=window.STONEFELLOW_CHAT,route=window.STONEFELLOW_NOTIFICATION_DRAWER?.discoveryEndpoint;
  const bar=document.querySelector('.vp3-d-bar');
  if(!bar||!window.VP3Discovery||window.VP3Education||!cfg?.userId||!cfg.workingAttentionBinding||!route)return;
  const url=new URL(route,location.href);
  if(url.origin!==location.origin)return;
  const owner=Number(cfg.userId),agent=Number(cfg.agentId||0),csrf=cfg.csrf,binding=cfg.workingAttentionBinding;
  const chat=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
  function current(){
    const c=window.STONEFELLOW_CHAT,id=Number(chat()?.conversationId?.()||0);
    return c?.workingAttentionBinding===binding&&c.csrf===csrf&&Number(c.userId)===owner&&Number(c.agentId||0)===agent
      &&!chat()?.isRestoring?.()&&!window.VP3ParticipantContinuity?.selectedContext?.()&&!participant&&Number.isSafeInteger(id)&&id>0?id:0;
  }
  function el(tag,text='',cls=''){
    const n=document.createElement(tag);if(cls)n.className=cls;n.textContent=text;return n;
  }
  const button=(text,fn,cls='')=>{
    const b=el('button',text,cls);b.type='button';
    b.addEventListener('click',event=>{if(event.isTrusted&&current()&&!pending)fn();});return b;
  };
  const action=(text,fn)=>button(text,fn,'vp3-d-primary');
  const hint=t=>el('p',t,'vp3-d-hint');
  const group=(...nodes)=>{const box=el('div','','vp3-d-actions');box.append(...nodes);return box;};
  const section=(title,caption)=>{
    const card=el('section');if(title)card.append(el('h3',title));if(caption)card.append(hint(caption));return card;
  };
  const panel=el('dialog','','vp3-discovery vp3-education'),header=el('header'),title=el('h2','Education');
  const body=el('div'),notice=el('p','','vp3-d-status');
  notice.setAttribute('role','status');title.id='vp3-edu-title';panel.setAttribute('aria-labelledby',title.id);
  header.append(title,button('Close',()=>panel.close()));panel.append(header,notice,body);document.body.append(panel);
  let session=null,pending=null,serial=0,participant=false,offset=0,entry=0;
  const stages={practice:'Practice',check:'Check your understanding',apply:'Apply it',completed:'Completed'};
  const kind={visual:'Visual study',story:'Scenario',snippet:'Calculation',lab:'Comparison'};
  const home=()=>request('education_home',{offset});
  function reset(){
    serial++;pending?.abort();pending=null;session=null;entry=0;body.replaceChildren();body.inert=false;notice.textContent='';
    if(panel.open)panel.close();
  }
  panel.addEventListener('close',()=>{if(!panel.open)reset();});
  async function request(name,extra={}){
    const id=current();
    if(!id||entry!==id||!panel.open||pending)return;
    const mine=++serial,controller=new AbortController();pending=controller;body.inert=true;
    const timeout=setTimeout(()=>controller.abort(),name==='education_create'?90000:20000);
    notice.textContent=name==='education_status'?'Checking delivery…':name==='education_workshop'?'Posting your example…':name==='education_create'?'Building an exercise…':name==='education_sources'?'Checking your available sources…':name==='education_home'||name==='education_open'?'Opening your lessons…':'Saving…';
    const payload={owner,agent,cid:id,csrf_token:csrf,action:name,...extra};
    if(session){payload.scope=session.scope;payload.revision=session.revision;}
    try{
      const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},body:JSON.stringify(payload)});
      const data=await response.json();
      if(serial!==mine||current()!==id||!panel.open)return;
      if(!response.ok||!data.ok){
        if([401,403,409].includes(response.status)){
          session=null;body.replaceChildren(group(button('Reload Education',home)));
          notice.textContent=response.status===409&&name==='education_create'?'This Chat or source has changed. Reopen Education to check for an active exercise.':response.status===409?'This lesson changed on another device. Reload to continue.':'This private exercise is unavailable.';
          return;
        }
        notice.textContent=response.status===503&&name==='education_create'?'Could not confirm a valid activity. Check Chat and your model settings before trying again.':response.status===422?'Check your choice or entry and try again.':'Could not confirm this change. Check Education before trying again.';
        return;
      }
      const state=data.state;
      if(state?.agent!==agent||state.owner!==owner||state.cid!==id||!state.scope)throw Error('scope');
      session=state;body.replaceChildren();notice.textContent='';title.textContent=state.name||'Education';
      if(!state.available){
        const intro=section('Learn with your specialists',state.reason==='owner_disabled'?'Enable Education in specialist settings to begin. Choose On request or Proactive.':'Check your specialist settings to see whether Education is available.');
        intro.append(button('Specialist settings',settings));body.append(intro);
      }else if(state.status)readiness(state);
      else if(state.tracks)build(state);
      else if(state.created)posted(state);
      else if(state.item)lesson(state.item,state.problem);
      else dashboard(state);
      if(name==='education_example'||name.endsWith('_order'))void window.VP3Discovery.refresh?.();
      panel.scrollTop=0;
    }catch{
      if(serial===mine)notice.textContent='Could not load Education. Close and reopen to check your saved work.';
    }finally{
      clearTimeout(timeout);if(serial===mine){pending=null;body.inert=false;}
    }
  }
  function settings(){panel.close();window.VP3SpecialistManagement?.open?.('education');}
  function open(id=0){
    if(!current()||panel.open)return false;
    // The previous close event may still be queued on a rapid reopen.
    reset();entry=current();offset=0;panel.showModal();
    if(Number.isSafeInteger(id)&&id>0)void request('education_open',{knowledge:id});else void home();
    return true;
  }
  function material(pick){
    const box=el('aside','','edu-material'),r=pick.resource||{};
    box.append(el('small',pick.type),el('strong',pick.title));
    if(pick.summary)box.append(hint(pick.summary));
    if(r.kind==='transcript'&&r.url){
      const url=new URL(r.url,location.href);
      if(url.origin===location.origin&&url.pathname.endsWith('/artist-listening.php')){
        const link=el('a','Open transcript · '+r.label);link.href=url;link.target='_blank';link.rel='noopener noreferrer';box.append(link);
      }
    }
    if(r.kind==='youtube'&&window.VP3_CHAT_YOUTUBE_V1?.attach){
      const load=button('Watch in Chat',()=>{
        if(!current()||!box.isConnected)return;
        if(r.expires_at<=Date.now()/1000){load.replaceWith(hint('This video link expired. Search again in Chat.'));return;}
        const host=el('div');host.append(el('div','','message-text'));load.replaceWith(host);
        host.dataset.vp3YoutubePrivate='1';
        window.VP3_CHAT_YOUTUBE_V1.attach(host,r);
      });
      box.append(load);
    }
    return box;
  }
  function build(s){
    const form=section('Build an exercise','Pick a specialist and a starting point. Use your own topic or choose recent activity.');
    const select=(label,items)=>{
      const wrapper=el('label',label),input=el('select');
      input.setAttribute('aria-label',label);
      for(const [key,text] of items)input.add(new Option(text,key));
      wrapper.append(input);form.append(wrapper);return input;
    };
    const field=select('Specialist',s.tracks.map(t=>[t.id,t.name]));
    const source=select('Starting point',[]);
    const preview=el('div');form.append(preview);
    const label=el('label','What would you like to learn?'),topic=el('input');topic.maxLength=120;topic.type='text';
    label.append(topic);form.append(label);
    const format=select('Activity format',[['auto','Choose for me'],...Object.entries(kind).map(([key,value])=>[key,value])]);
    const create=action('Build and post in Chat',()=>{
      if(!topic.value.trim()&&!source.value){topic.focus();notice.textContent='Choose an activity or enter a topic.';return;}
      void request('education_create',{family:field.value,kind:format.value,topic:topic.value.trim(),pick:source.value});
    });
    function describeSource(){
      const pick=s.sources.find(p=>p.family===field.value&&p.key===source.value);
      const track=s.tracks.find(t=>t.id===field.value);
      preview.replaceChildren();
      topic.placeholder=pick?'Optional focus':track.example;
      if(pick)preview.append(material(pick));
      else preview.append(button('Try “'+track.example+'”',()=>{topic.value=track.example;topic.focus();}));
      if(!pick&&field.value==='media'&&chat()?.stageSpecialistPrompt)preview.append(button('Find a YouTube video',()=>{
        const id=current();if(!id)return;
        panel.close();chat().stageSpecialistPrompt('Search YouTube for '+topic.value.trim(),id);
      }));
    }
    function pickTrack(){
      source.replaceChildren(new Option('My own topic',''));
      for(const pick of s.sources.filter(p=>p.family===field.value))source.add(new Option(pick.type+' · '+pick.title,pick.key));
      describeSource();
    }
    field.addEventListener('change',pickTrack);source.addEventListener('change',describeSource);pickTrack();
    form.append(hint('Your selected reference and topic go to your configured model. The exercise appears in this private Chat. Sharing a response saves a copy in Knowledge.'),
      group(create,button('Back to exercises',home)));
    body.append(form);
    const status=el('details','','edu-status');status.append(el('summary','Source availability'));
    const labels={transcripts:'Transcripts',media:'YouTube',commerce:'Recorded purchases',activity:'Chat and specialist activity'};
    const states={ready:'Available',empty:'No eligible items',restricted:'Access restricted',unavailable:'Unable to check'};
    for(const [id,value] of Object.entries(s.coverage))status.append(hint(labels[id]+' · '+states[value]));
    body.append(status);
  }
  function posted(s){
    const info=section('Posted in Chat',s.presentation==='modal'?'Open the Chat card to launch the larger activity.':'Try the exercise directly in the conversation.');
    info.append(group(action('Show exercise',()=>{panel.close();void window.VP3Discovery.open();}),button('Return to Chat',()=>panel.close())));
    body.append(info);
    if(current()===s.cid){
      void window.VP3Discovery.refresh?.();
      Promise.resolve(chat()?.syncConversation?.(s.cid)).catch(()=>{});
    }
  }
  function readiness(s){
    const r=s.status,when=epoch=>new Date(epoch*1000).toLocaleString();
    const reasons={paused:'Activities are paused. Resume in Focus & Curiosity.',
      active:'There is an open exercise. Finish or skip it before the next invitation.',
      education_on_request:'Education is set to On request. Choose Proactive to use practice progress in background reviews.',
      curiosity_off:'Enable Curiosity and set it to Proactive to receive learning invitations.',
      cooldown:'The next invitation is eligible after '+when(r.next_at)+'. You can still request an exercise.',
      worker_waiting:'Waiting for the background service. Open Initiative Debug for the latest review.',
      eligible:'A background review can suggest an exercise when there is a useful idea.'};
    const labels={vp3_cloud:'VP3 Cloud',homeserver:'HomeServer',none:'No route',ready:'Available',
      provider_configuration:'Check model provider settings',quota_exhausted:'Model allowance exhausted',
      service_disabled:'Model service is disabled',route_check_required:'Waiting for a route check',route_unavailable:'No model route available'};
    const describe=value=>labels[value]||String(value||'unknown').replaceAll('_',' ');
    const auto=section('Automatic invitations',reasons[r.reason]||'Delivery status is unavailable.');
    auto.append(hint('Background worker · '+describe(r.worker)),hint('Initiative · '+describe(r.worker_reason)));
    if(r.last_success&&Number.isFinite(Date.parse(r.last_success)))auto.append(hint('Last successful worker check · '+new Date(r.last_success).toLocaleString()));
    const manual=section('Custom exercises',describe(r.route)+' · '+describe(r.model));
    manual.append(hint(s.filing?'Private Knowledge saving is available.':'Knowledge saving is unavailable. Check your permissions.'),
      hint('Quick start examples use no model. This check does not generate an exercise.'));
    const recent=section('Learning reviews','');
    const reviews=s.history?.reviews||[];
    if(!reviews.length)recent.append(hint('No learning reviews recorded in this Chat yet.'));
    for(const review of reviews.slice(0,3)){
      const row=el('div','','edu-row');
      const message=review.message_id?' · Message '+review.message_id:'';
      row.append(el('strong',review.outcome+message),hint(when(review.at)+' · Run '+review.run));
      if(review.considered.length)row.append(hint('Considered · '+review.considered.join(', ')));
      if(review.connected)row.append(hint('Possible connections · '+review.connected));
      if(review.selected.length)row.append(hint('Selected · '+review.selected.join(' + ')));
      if(review.format)row.append(hint([review.format,review.presentation].filter(Boolean).join(' · ')));
      recent.append(row);
    }
    body.append(auto,recent,manual,group(action('Back to exercises',home),button('Specialist settings',settings)));
  }
  function presentation(s,item=null){
    const order=s.order;
    if(!order)return;
    const change=(name,extra={})=>request('education_'+name+'_order',{order_revision:order.revision,
      ...(item?{knowledge:item.id,version:item.version}:{}),...extra});
    if(order.first||order.preview||order.steps?.length){
      const demo=section(order.preview?'Preview · Worked example first':'Worked example');
      if(order.steps?.length){
        const list=el('ol');
        for(const step of order.steps)list.append(el('li',step));
        demo.append(list);body.append(demo);
      }
    }else if(item&&s.filing){
      const control=group(button('Show a worked example',()=>request('education_example',{knowledge:item.id,version:item.version})));
      body.append(control);
    }
    const p=order.personal;
    if(!item&&p?.history?.length){
      const log=el('details','','edu-status');log.append(el('summary','Presentation history'));
      for(const entry of p.history){
        const label={dismiss:'Dismissed',accept:'Accepted',keep:'Kept',modify:'Edited',restore:'Restored'}[entry.decision];
        log.append(hint(label+' · '+new Date(entry.at*1000).toLocaleDateString()+' '+entry.summary));
      }
      body.append(log);
    }
    if(p?.phase==='trial'||p?.phase==='review'){
      const ended=p.phase==='review',decide=op=>change(op,{ticket:p.ticket});
      const card=section(p.blocked?'Trial paused':ended?'Keep examples first?':'Trying examples first',p.blocked?
        'Your access or lesson settings changed. The original order applies.':ended?'Your original order is back.':'Ends '+new Date(p.until*1000).toLocaleString());
      const choices=group();
      if(!p.blocked){
        card.append(hint(p.summary));
        if(p.filed)card.append(hint('Saved in Knowledge · Learning exercises · Personalization reviews'));
        else if(ended&&s.filing)card.append(button('Save review to Knowledge',()=>decide('file')));
        choices.append(action('Keep changes',()=>decide('keep')),button('Only after a missed answer',()=>decide('modify')));
      }
      choices.append(button(ended?'Keep original':'Restore original',()=>decide('restore')));
      card.append(choices);body.append(card);
    }else if(order.undo){
      const card=section(order.paused?'Example setting paused':order.adaptive?'Examples after a missed answer':'Worked examples first',order.reason);
      card.append(hint('Only Education for this agent uses this order.'),button('Undo example setting',()=>change('undo')));
      body.append(card);
    }else if(order.dismissed&&!item&&s.filing){
      const card=section('Practice first','Automatic example suggestions are off for this agent.');
      card.append(button('Allow example suggestions',()=>change('reset')));body.append(card);
    }else if(order.suggest){
      const card=section(order.preview?'Use this order for future lessons?':'Show worked examples first?',
        'You asked for examples on two questions. This changes Education for this agent across your private lessons. Your other agents and specialists stay as they are.');
      if(order.preview){
        card.append(hint('The preview expires in 15 minutes. Try this for seven days to compare practice results. The original order returns automatically.'),
          group(action('Try for a week',()=>change('try',{preview:order.preview})),button('Use examples first',()=>change('accept',{preview:order.preview})),
            button('Keep current order',()=>change('dismiss'))));
      }else card.append(group(action('Preview change',()=>change('preview')),button('Dismiss',()=>change('dismiss'))));
      body.append(card);
    }
  }
  function dashboard(s){
    const intro=section('Continue learning',s.goal||'Explore an idea, try a variation and test what you learned.');
    intro.className='edu-intro';
    if(!s.paused)intro.append(s.active?action('Open current exercise',()=>{panel.close();void window.VP3Discovery.open();}):action('New exercise',()=>request('education_sources')));
    if(s.active)intro.append(hint(s.active));
    if(s.next&&!s.active)intro.append(el('p',s.next.title),button(s.next.label,()=>request('education_open',{knowledge:s.next.id})));
    intro.append(group(button('Focus & Curiosity',()=>{panel.close();void window.VP3Discovery.open();}),button('Specialist settings',settings)));
    body.append(intro);
    presentation(s);
    if(!s.filing)body.append(hint('Private exercise saving requires Knowledge access and Database Upgrade.'));
    let quick;
    if(s.workshops?.length){
      const examples=section('Quick start','These examples post directly in Chat. They use fictional data and require no model call.');
      for(const w of s.workshops){
        const item=el('article','','edu-row');
        item.append(el('small',kind[w.kind]+' · '+(w.presentation==='inline'?'In Chat':'Opens in a larger window')),
          el('h4',w.title),button('Post example',()=>request('education_workshop',{family:w.family})));
        examples.append(item);
      }
      if(!s.items.length||s.home){quick=examples;body.append(examples);}
      else{
        const more=el('details','','edu-status');more.append(el('summary','Quick start examples'),examples);body.append(more);
      }
    }
    const list=section('My exercises','Each shared lesson stays in your private Knowledge folder.');
    if(!s.items.length)list.append(hint('Choose More like this or Different angle on a Chat exercise to keep a copy here.'));
    for(const item of s.items){
      const card=el('article','','edu-row');
      card.append(el('small',kind[item.kind]+' · '+item.topic),el('h4',item.title),
        hint(stages[item.stage]+' · '+item.practice+' saved practice attempts · '+item.correct+' of '+item.checks+' checks correct'));
      card.append(button(item.stage==='completed'?'Review exercise':'Continue',()=>request('education_open',{knowledge:item.id})));
      list.append(card);
    }
    const pages=group();
    if(s.offset)pages.append(button('Newer',()=>{offset-=12;void home();}));
    if(s.more)pages.append(button('Older',()=>{offset+=12;void home();}));
    list.append(pages);body.append(list);
    const info=section('Activity',s.mode==='proactive'?'Education can suggest exercises during background reviews.':'Education works when you ask.');
    info.append(hint(s.paused?'Curiosity is paused. Saved exercises are still available.':'Chat invitations expire after 24 hours. Shared exercises stay available for replay.'));
    if(!s.paused){
      if(s.active)info.append(hint('One activity is open. Finish or skip it before starting another.'));
      else if(!s.can_suggest)info.append(hint('Enable Proactive for Education and Curiosity to use saved progress in automatic suggestions.'));
      else if(s.next_at*1000>Date.now())info.append(hint('Next invitation eligible after '+new Date(s.next_at*1000).toLocaleString()+'.'));
      else info.append(hint('An automatic exercise requires a fresh idea and an available background worker.'));
    }
    info.append(button('Check delivery',()=>request('education_status')));
    body.append(info);
    if(s.home&&window.VP3Discovery.mountHome){
      if(!quick)quick=section('Quick start',s.active?'Finish your current exercise to choose another example.':
        s.paused?'Resume activities in Focus & Curiosity to see examples.':'No examples available right now.');
      window.VP3Discovery.mountHome(body,s,'education',{continue:intro,examples:quick,exercises:list,delivery:info});
    }
  }
  function describe(a){
    return [a.choice,...(a.inputs||[]).map(x=>x.label+' '+x.value),...(a.priorities||[]).map(x=>x.label+' '+x.weight+'/10'),a.result].filter(Boolean).join(' · ')||'No option selected';
  }
  function lesson(item,problem){
    const p=item.progress,ref={knowledge:item.id,version:item.version};
    notice.textContent=item.notice||'';
    const intro=section();intro.className='edu-intro';
    const link=el('a','View in Knowledge','vp3-d-knowledge');link.href=item.url;link.target='_blank';link.rel='noopener';
    intro.append(group(button('All exercises',home),link),el('h3',stages[item.stage]));
    const steps=el('ol','','edu-steps');
    for(const [key,label] of Object.entries(stages)){
      const step=el('li',label);if(key===item.stage)step.setAttribute('aria-current','step');steps.append(step);
    }
    intro.append(steps);body.append(intro);
    presentation(session,item);
    if(p.unassisted_checks)body.append(hint('Without a worked example or guided practice, you answered '+p.unassisted_correct+' of '+p.unassisted_checks+' checks correctly.'));
    const saved=section('Compare attempts');
    saved.append(el('strong','First attempt'),hint(describe(p.initial)));
    if(p.attempts.length){
      saved.append(el('strong','Latest practice'),hint(describe(p.attempts[0])));
      if(p.attempts.length>1){
        const history=el('details');history.append(el('summary','Earlier attempts'));
        for(const a of p.attempts.slice(1))history.append(hint(new Date(a.at*1000).toLocaleString()+' · '+describe(a)));
        saved.append(history);
      }
    }
    if(p.attempts.length){
      const check=section('Check your understanding',p.correct+' of '+p.checks+' correct');
      if(p.last_check){
        const reply=el('div','','vp3-d-lesson');
        reply.append(el('strong',p.last_check.correct?'Correct':'Worked answer'),el('p',p.last_check.prompt),el('p',String(p.last_check.answer)),hint(p.last_check.hint));check.append(reply);
      }
      if(problem.support)check.append(el('strong',problem.level==='guided'?'Guided practice':'Next challenge'),hint(problem.support));
      const field=el(problem.options?'select':'input');
      if(problem.options){field.add(new Option('Choose an answer',''));problem.options.forEach((v,i)=>field.add(new Option(v,String(i))));}
      else{field.type='number';field.step='any';field.inputMode='decimal';field.placeholder='Your prediction';}
      field.setAttribute('aria-label','Your prediction');
      const help=el('details');help.append(el('summary','Show a hint'),hint(problem.hint));
      check.append(el('p',problem.prompt),help,field,group(action('Check answer',()=>{
        if(field.value===''||!Number.isFinite(Number(field.value))){field.focus();return;}
        void request('education_check',{...ref,prediction:Number(field.value)});
      })));
      body.append(check);
    }
    if(p.correct){
      const apply=section('Apply it','Describe one way you could use this idea in a project. Your note stays in this lesson.');
      const note=el('textarea');note.rows=3;note.maxLength=300;note.setAttribute('aria-label','How I will use this');note.value=p.reflection||'';
      apply.append(note,group(action(p.reflection?'Update application':'Finish exercise',()=>{
        const reflection=note.value.replace(/\s+/g,' ').trim();if(!reflection){note.focus();return;}
        void request('education_apply',{...ref,reflection});
      })));body.append(apply);
    }
    body.append(saved);
    if(session.filing){
      body.append(window.VP3Discovery.practiceCard(item.lesson,data=>request('education_practice',{...ref,...data})));
    }
  }
  function launch(){
    if(!current())return;
    window.VP3ChatSpecialists?.update?.('education:lessons',{type:'education',label:'Education',presence:true,keepLauncher:true,inline:false,
      title:'Learning exercises',detail:'Continue your private exercises and check your progress.',viewLabel:'Open Education',status:'Lessons',state:'idle',onView:()=>open()});
    const params=new URL(location.href).searchParams;
    const target=params.get('education');
    if(target&&(target==='home'||/^[1-9][0-9]{0,15}$/.test(target))&&(!params.has('conversation_id')||Number(params.get('conversation_id'))===current())){
      if(open(Number(target))){const here=new URL(location.href);here.searchParams.delete('education');history.replaceState(history.state,'',here);}
    }
  }
  bar.append(button('Education',()=>open(),'vp3-edu-open'));
  window.VP3Education=Object.freeze({open,material});
  window.addEventListener('vp3:chat-context-ready',launch);
  window.addEventListener('stonefellow:chat-context-changing',reset);
  window.addEventListener('vp3:participant-selection-changed',()=>{reset();launch();});
  window.addEventListener('vp3:participant-task-context',e=>{participant=Number(e.detail?.participant_id||0)>0;reset();launch();});
  window.addEventListener('vp3:specialist-management-updated',e=>{
    const managed=e.detail?.state?.specialists?.find(s=>s.id==='education');
    if(panel.open&&session?.available&&!managed?.active)reset();
    launch();
  });
  document.addEventListener('visibilitychange',()=>{
    if(!document.hidden&&panel.open&&!current())reset();
  });
  window.addEventListener('pagehide',reset);
  launch();
})();
