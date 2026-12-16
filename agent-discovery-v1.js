(() => {
  'use strict';
  if(window.VP3Discovery)return;
  const cfg=window.STONEFELLOW_CHAT, endpoint=window.STONEFELLOW_NOTIFICATION_DRAWER?.discoveryEndpoint;
  const shell=document.getElementById('chatComposerShell'),thread=document.getElementById('chatThread');
  if(!shell||!thread||!cfg?.userId||!cfg.csrf||!cfg.workingAttentionBinding||!endpoint)return;
  const url=new URL(endpoint,location.href);
  if(url.origin!==location.origin)return;
  const owner=Number(cfg.userId),agent=Number(cfg.agentId||0),binding=cfg.workingAttentionBinding,csrf=cfg.csrf;
  const chat=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
  function current(){
    const live=window.STONEFELLOW_CHAT,cid=Number(chat()?.conversationId?.()||0);
    return live?.workingAttentionBinding===binding&&live.csrf===csrf&&Number(live.userId)===owner&&Number(live.agentId||0)===agent
      &&Number.isSafeInteger(cid)&&cid>0&&!chat()?.isRestoring?.()&&!window.VP3ParticipantContinuity?.selectedContext?.()?cid:0;
  }
  const node=(tag,text='',cls='')=>{
    const n=document.createElement(tag);if(cls)n.className=cls;if(text)n.textContent=text;return n;
  };
  const button=(label,fn,cls='')=>{
    const b=node('button',label,cls);b.type='button';b.addEventListener('click',e=>{if(e.isTrusted)fn();});return b;
  };
  const row=(...items)=>{const n=node('div','','vp3-d-actions');n.append(...items);return n;};
  const hint=text=>node('p',text,'vp3-d-hint');
  const bar=node('div','','vp3-d-bar'),pill=button('Focus & Curiosity',()=>void open());
  bar.hidden=true;bar.append(pill);shell.prepend(bar);
  const panel=node('dialog','','vp3-discovery');
  panel.setAttribute('aria-labelledby','vp3-d-heading');
  const header=node('header'),heading=node('h2','Focus & Curiosity');
  heading.id='vp3-d-heading';
  const close=button('Close',()=>panel.close(),'vp3-d-close');
  header.append(heading,close);
  const content=node('div','','vp3-d-content'),notice=node('p','','vp3-d-status');
  notice.setAttribute('role','status');panel.append(header,notice,content);document.body.append(panel);
  let state=null,serial=0,inflight=null,busy=false,timer=0;
let clockOffset=0,activityOnly=false,refreshPost=0,expiresTimer=0,mini=null,miniKey='';
  const postSelector='[data-vp3-discovery-post][data-chat-message-role="assistant"]';
  function resetPosts(){
    thread.querySelectorAll('.vp3-d-inline').forEach(host=>host.remove());
    mini=null;miniKey='';activityOnly=false;
    clearTimeout(refreshPost);clearTimeout(expiresTimer);
  }
  function activeCard(t){
    const key=state.scope+'|'+t.id+'|'+t.message_id+'|'+t.created+'|'+state.filing+'|'+(t.material?.type||'');
    if(!mini||miniKey!==key){mini=trialCard(t);miniKey=key;}
    return mini;
  }
  function knowledgeLink(r){
    if(!r?.knowledge_url)return null;
    const target=new URL(r.knowledge_url,location.href);
    if(target.origin!==location.origin||!target.pathname.endsWith('/knowledge.php'))return null;
    const link=node('a','View in Knowledge','vp3-d-knowledge');
    link.href=target.href;link.target='_blank';link.rel='noopener';
    return link;
  }
  function openActivity(t){
    if(!state||state.cid!==current()||t.id!==state.trial?.id||busy||panel.open)return;
    activityOnly=true;panel.showModal();render('');
  }
  // Attach actions only to server-confirmed messages in the current private Chat.
  function personalPosts(){
    const active=new Set();
    for(const n of state.personal||[]){
      if(!Number.isSafeInteger(n.message_id)||n.message_id<=0||!['education','operator'].includes(n.kind))continue;
      const post=thread.querySelector('[data-chat-message-role="assistant"][data-chat-conversation-id="'+state.cid+'"][data-chat-message-id="'+n.message_id+'"]');
      if(!post)continue;
      const existing=post.querySelector('.vp3-personal-post');
      if(existing){active.add(existing);continue;}
      const host=node('div','','vp3-d-inline vp3-personal-post');
      const label=n.kind==='operator'?'Operator':'Education';
      const launch=button((n.review?'Review trial in ':'View suggestion in ')+label,()=>{
        if(!current()||state?.cid!==current()||!state.personal?.some(r=>r.message_id===n.message_id))return;
        if(n.kind==='operator')void window.VP3PhoneWorkspaceV1?.openOperator?.(launch);
        else window.VP3Education?.open(n.lesson);
      },'vp3-d-primary');
      host.append(row(launch));(post.querySelector('.message-body')||post).append(host);active.add(host);
    }
    thread.querySelectorAll('.vp3-personal-post').forEach(el=>{if(!active.has(el))el.remove();});
  }
  function fillPosts(){
    if(!state||state.cid!==current())return;
    const t=state.trial;
    const nearBottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<=32;
    personalPosts();
    if(!t){mini=null;miniKey='';}
    clearTimeout(expiresTimer);
    if(t?.expires){
      const left=t.expires*1000-(Date.now()+clockOffset);
      expiresTimer=setTimeout(()=>{if(state?.trial===t){clear();void sync();}},Math.min(86401000,Math.max(1000,left)));
    }
    for(const post of thread.querySelectorAll(postSelector)){
      if(Number(post.dataset.chatConversationId)!==state.cid)continue;
      const mid=Number(post.dataset.chatMessageId);
      if(!Number.isSafeInteger(mid)||mid<1)continue;
      const active=mid===t?.message_id;
      const saved=state.responses.find(r=>r.message_id===mid);
      const key=state.scope+'|'+(active?t.id+'|'+t.presentation+'|'+state.filing+'|'+(t.material?.type||''):saved?JSON.stringify(saved):'closed');
      let host=post.querySelector('.vp3-d-inline');
      if(host?.dataset.viewKey===key)continue;
      if(!host){
        host=node('div','','vp3-d-inline');
        (post.querySelector('.message-body')||post).append(host);
      }
      host.dataset.viewKey=key;host.replaceChildren();
      if(active&&t.presentation==='inline'){
        host.append(activeCard(t));
      }else if(active){
        const preview=node('section','','vp3-d-preview');
        preview.append(node('small','Interactive exercise · '+t.activity.topic),node('h3',t.activity.title),
          node('p',t.lesson.share),node('p',t.lesson.teach),
          button('Open activity',()=>openActivity(t),'vp3-d-primary'));
        host.append(preview);
      }else{
        const summary=node('section','','vp3-d-finished');
        if(saved){
          summary.append(node('strong',saved.title),hint([reactions[saved.answer],saved.choice,saved.result].filter(Boolean).join(' · ')));
          const link=knowledgeLink(saved);
          if(link)summary.append(link);
        }else summary.append(hint('This activity has ended.'));
        host.append(summary);
      }
      const status=node('p','','vp3-d-status');status.setAttribute('role','status');host.append(status);
    }
    if(nearBottom&&thread.dataset.view==='chat')thread.scrollTop=thread.scrollHeight;
  }
  function saving(text='',locked=false){
    notice.textContent=text;
    const host=thread.querySelector('.vp3-d-inline:has(.vp3-d-activity,.vp3-d-preview)');
    if(host){
      host.inert=locked;
      const status=host.querySelector('.vp3-d-status');if(status)status.textContent=text;
    }
  }
  window.addEventListener('vp3:chat-message-persisted',event=>{
    const post=event.detail?.element;
    if(!post||!thread.contains(post)||event.detail.agentId!==agent)return;
    if(state?.cid===current()&&state?.personal?.some(n=>n.message_id===Number(post.dataset.chatMessageId)))personalPosts();
    if(!post.matches(postSelector))return;
    clearTimeout(refreshPost);
    refreshPost=setTimeout(()=>{
      if(!current()||!thread.contains(post))return;
      if(Number(post.dataset.chatMessageId)===state?.trial?.message_id)fillPosts();
      else if(!busy)void sync();
    },45);
  });
  function snippet(section,a){
    const values=a.inputs.map(x=>x.initial),fields=[],out=node('output','','vp3-d-total');
    const formula=node('code'),box=node('div','','vp3-d-snippet');
    out.setAttribute('aria-live','polite');out.setAttribute('aria-label',a.output);
    function run(){
      const stack=[];
      for(const op of a.program){
        if(Number.isInteger(op))stack.push([op,String(op)]);
        else if(/^x[0-3]$/.test(op)){
          const i=Number(op[1]);stack.push([values[i],a.inputs[i].label]);
        }else{
          const [y,yl]=stack.pop(),[x,xl]=stack.pop();
          const n=op==='+'?x+y:op==='-'?x-y:op==='*'?x*y:op==='/'&&Math.abs(y)>=1e-9?x/y:NaN;
          stack.push([Number.isFinite(n)&&Math.abs(n)<=1e12?n:NaN,'('+xl+' '+op+' '+yl+')']);
        }
      }
      const [n,expression]=stack[0];
      formula.textContent=a.output+' = '+expression;
      out.textContent=Number.isFinite(n)?a.output+'  '+n.toLocaleString(undefined,{maximumFractionDigits:4}):'Try another value. This calculation is undefined.';
      box.dataset.valid=String(Number.isFinite(n));
    }
    a.inputs.forEach((spec,i)=>{
      const label=node('label','','vp3-d-slider'),input=node('input'),value=node('output',String(spec.initial));
      input.type='range';input.min=spec.min;input.max=spec.max;input.step=1;input.value=spec.initial;input.setAttribute('aria-label',spec.label);
      input.addEventListener('input',()=>{values[i]=Number(input.value);value.textContent=input.value;run();});
      fields.push(input);label.append(node('span',spec.label),input,value);box.append(label);
    });
    const reset=button('Reset',()=>{fields.forEach((input,i)=>{input.value=a.inputs[i].initial;input.dispatchEvent(new Event('input'));});});
    box.prepend(formula);box.append(out,row(button('Run calculation',run),reset));run();section.append(box);
    return {values,box};
  }
  function clear(){
    closeDirectory();resetPosts();
    serial++;inflight?.abort();inflight=null;busy=false;content.inert=false;clearTimeout(timer);
    state=null;bar.hidden=true;pill.textContent='Focus & Curiosity';panel.close();content.replaceChildren();notice.textContent='';
  }
  function schedule(){
    clearTimeout(timer);
    if(!document.hidden)timer=setTimeout(()=>{if(panel.open||busy)schedule();else void sync();},75000);
  }
  function updateBar(){
    const ready=!!state?.trial&&!state.trial.message_id;
    bar.hidden=!state||state.cid!==current()||thread.dataset.view&&thread.dataset.view!=='chat';
    pill.classList.toggle('has-idea',ready);
    pill.textContent=ready?'Explore · '+state.trial.activity.title:state?.focus?'Focus · '+state.focus.topic:'Focus & Curiosity';
    pill.title=pill.textContent;
  }
  async function sync(change=null,success=''){
    const cid=current();
    if(!cid||document.hidden){if(!cid)clear();return;}
    if(busy||change&&(!state||state.cid!==cid))return;
    if(state?.cid!==cid&&state)clear();
    if(!change&&panel.open&&state)return;
    const sent=++serial;
    inflight?.abort();const request=new AbortController();inflight=request;
    const limit=setTimeout(()=>request.abort(),14000);
    const payload={owner,agent,cid,csrf_token:csrf,action:'read'};
    if(change){
      busy=true;Object.assign(payload,change,{revision:state.revision,scope:state.scope});
      saving('Saving…',true);content.inert=true;
    }
    try{
      const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:request.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},body:JSON.stringify(payload)});
      const data=await response.json();
      if(sent!==serial||cid!==current())return;
      if(!response.ok||data.ok!==true){
        if([401,403,409].includes(response.status)){
          clear();
          if(change&&response.status===409){void sync();return;}
          return;
        }
        throw Error(response.status===422?'Check your topic or choice.':'The current activity could not be verified.');
      }
      const s=data.state;
      if(s?.cid!==cid||s.owner!==owner||s.agent!==agent||!Number.isSafeInteger(s.revision)||!Array.isArray(s.responses)
        ||typeof s.scope!=='string')throw Error('Refresh this Chat to check the current activity.');
      const serverTime=Date.parse(response.headers.get('Date'));
      if(Number.isFinite(serverTime))clockOffset=serverTime-Date.now();
      if(state&&state.scope!==s.scope)closeDirectory();
      state=s;updateBar();updateReviews(Array.isArray(s.learning_reviews)?s.learning_reviews:[]);
      updateEveryday(s.recent);
      if(change)saving('');
      fillPosts();
      if(panel.open){
        if(activityOnly&&!state.trial)panel.close();
        else render(success);
      }
      if(change)window.dispatchEvent(new Event('vp3:discovery-updated'));
      if(!change&&s.personal?.some(n=>n.message_id===0)){
        // Use the existing authenticated poll as a fallback when the worker is late.
        setTimeout(()=>{if(state===s&&current()===cid&&!busy&&!panel.open)void sync({action:'personal_notice'});},0);
      }
      return true;
    }catch(error){
      if(sent!==serial)return;
      if(change)saving(error.message==='Check your topic or choice.'?error.message:'Save could not be confirmed. Check your connection and try again.');
      else {closeDirectory();resetPosts();state=null;bar.hidden=true;content.replaceChildren();notice.textContent='Could not load this activity. Please try again.';}
    }finally{
      clearTimeout(limit);
      if(sent===serial){busy=false;inflight=null;content.inert=false;schedule();}
    }
  }
  async function open(){
    if(!current()||busy||panel.open)return;
    activityOnly=false;heading.textContent='Focus & Curiosity';state=null;notice.textContent='Checking your latest activity…';content.replaceChildren();panel.showModal();
    await sync();
  }
  function stage(prompt){
    if(!state||current()!==state.cid)return;
    if(chat()?.stageSpecialistPrompt?.(prompt,state.cid)){
      panel.close();document.getElementById('chatInput')?.focus();
    }else notice.textContent='Your current draft is safe. Finish it before starting a new one.';
  }
  // No provider markup, native links, scripts or model-authored code are executed.
  function illustration(a){
    const canvas=node('canvas');canvas.width=1200;canvas.height=720;
    canvas.setAttribute('role','img');canvas.setAttribute('aria-label',a.title+' · '+a.why);
    const c=canvas.getContext('2d');c.scale(2,2);c.fillStyle=a.background;c.fillRect(0,0,600,360);
    for(const [kind,x,y,w,h,angle,tint] of a.shapes){
      c.save();c.translate(x,y);c.rotate(angle*Math.PI/180);c.fillStyle=tint;c.strokeStyle=tint;
      c.beginPath();
      if(kind==='rect')c.rect(-w/2,-h/2,w,h);
      if(kind==='ellipse')c.ellipse(0,0,w/2,h/2,0,0,2*Math.PI);
      if(kind==='line'){c.lineWidth=h;c.moveTo(-w/2,0);c.lineTo(w/2,0);c.stroke();}
      if(kind==='triangle'||kind==='diamond'){
        c.moveTo(0,-h/2);c.lineTo(w/2,kind==='diamond'?0:h/2);
        if(kind==='diamond')c.lineTo(0,h/2);c.lineTo(-w/2,kind==='diamond'?0:h/2);c.closePath();
      }
      c.fill();c.restore();
    }
    return canvas;
  }
  function trialCard(trial,practice=null){
    const a=trial.activity,section=node('section','','vp3-d-activity');
    const formats={snippet:'Live calculation',lab:'Interactive comparison',visual:'Visual study',story:'What if'};
    section.append(node('small',formats[a.kind]+' · '+a.topic),node('h3',a.title),node('p',a.why));
    const names={chat:'Your Chat',education:'Education',transcripts:'Transcriptions',commerce:'Commerce',tasks:'Tasks & Lists',media:'Media',planning:'Planning',research:'Research',canvas:'Canvas Apps',github:'GitHub'};
    const lesson=trial.lesson;
    const lessonBox=node('div','','vp3-d-lesson');
    lessonBox.append(node('strong','Something to try'),node('p',lesson.share),node('p',lesson.teach));
    section.append(lessonBox);
    if(trial.material&&window.VP3Education?.material)section.append(window.VP3Education.material(trial.material));
    if(a.kind==='visual')section.append(illustration(a));
    const why=node('details');why.append(node('summary','Why this idea?'),
      hint('Based on '+trial.from.map(id=>names[id]||id).join(' + ')),
      node('b','What you might want to learn'),node('p',lesson.learning_goal),
      node('b','What I’m curious about'),node('p',lesson.learn_about_owner));
    if(!practice)section.append(why);
    const calculation=a.kind==='snippet'?snippet(section,a):null;
    const weights=[],buttons=[];
    const cards=node('div','','vp3-d-choices'),out=node('div','','vp3-d-answer');
    out.setAttribute('aria-live','polite');
    let choice=null;
    function choose(i){
      choice=i;buttons.forEach((b,j)=>b.setAttribute('aria-pressed',String(i===j)));
      out.replaceChildren(node('b',a.choices[i].label),node('p',a.choices[i].result));
    }
    function calculate(){
      const total=weights.reduce((s,n)=>s+n,0);
      a.choices.forEach((c,i)=>{
        const value=c.ratings.reduce((s,n,j)=>s+n*weights[j],0);
        const score=total?Math.round(10*value/total):null;
        buttons[i].lastChild.textContent=score===null?'—':score+'%';
        buttons[i].style.setProperty('--fit',(score||0)+'%');
      });
    }
    if(a.kind==='lab'){
      section.append(hint('Move the sliders to see how each option fits your priorities. These scores are illustrative.'));
      a.axes.forEach((axis,i)=>{
        weights.push(5);
        const label=node('label','','vp3-d-slider'),name=node('span',axis),slider=node('input'),value=node('output','5');
        slider.type='range';slider.min=0;slider.max=10;slider.value=5;slider.setAttribute('aria-label',axis);
        slider.addEventListener('input',()=>{weights[i]=Number(slider.value);value.textContent=slider.value;calculate();});
        label.append(name,slider,value);section.append(label);
      });
    }
    section.append(node('h4',a.question));
    a.choices.forEach((item,i)=>{
      const b=button(item.label,()=>choose(i));b.setAttribute('aria-pressed','false');
      if(a.kind==='lab')b.append(node('b'));
      buttons.push(b);cards.append(b);
    });
    if(a.kind==='lab')calculate();
    if(practice){
      section.append(cards,out);
      const info=hint('Choose an option and save your practice attempt.');info.setAttribute('role','status');
      section.append(info,button('Save practice',()=>{
        if(choice===null){info.textContent='Pick an option first.';return;}
        if(calculation?.box.dataset.valid==='false'){info.textContent='Try a value with a defined result.';return;}
        practice({choice,weights,...(calculation?{values:calculation.values}:{})});
      },'vp3-d-primary'));
      return section;
    }
    section.append(cards,out,hint('Try it privately. '+(state.filing?'Sharing saves this exercise in Knowledge › Learning exercises. ':'Knowledge saving is unavailable. Sharing saves your reaction with this agent only. ')+
      'More and Different include your selection'+(a.kind==='lab'||calculation?', inputs and result':'')+'. Pass saves just your reaction.'));
    const send=answer=>{
      if(answer!=='pass'&&calculation?.box.dataset.valid==='false'){
        saving('Choose inputs that give a valid result.');return;
      }
      const data={action:'answer',answer,id:trial.id};
      if(answer!=='pass')Object.assign(data,{choice,weights},calculation?{values:calculation.values}:{});
      void sync(data,'Saved for this topic. Change or forget your reaction below.');
    };
    section.append(row(button('More like this',()=>send('more'),'vp3-d-primary'),button('Different angle',()=>send('different')),
      button('Pass',()=>send('pass')),button('Skip without saving',()=>void sync({action:'skip',id:trial.id},'Skipped. No reaction saved.'))));
    return section;
  }
  function focusSection(){
    const section=node('section'),focus=state.focus;
    section.append(node('h3','Current focus'));
    if(focus)section.append(node('strong',focus.topic),hint(focus.until?'Until '+new Date(focus.until*1000).toLocaleString():'Until you clear it'));
    section.append(hint('Move related questions up and guide upcoming specialist reviews. Urgent items still come through.'));
    const form=node('form'),field=node('input'),duration=node('select');
    field.maxLength=90;field.required=true;field.placeholder='A project, a goal or something to explore';field.value=focus?.topic||'';
    field.setAttribute('aria-label','Focus topic');duration.setAttribute('aria-label','Focus duration');
    for(const [n,label] of [[3600,'1 hour'],[86400,'24 hours'],[604800,'7 days'],[0,'Until cleared']])duration.add(new Option(label,n));
    duration.value=86400;
    const save=node('button',focus?'Update focus':'Set focus','vp3-d-primary');save.type='submit';
    const controls=row(duration,save);
    if(focus)controls.append(button('Clear',()=>void sync({action:'clear_focus'},'Focus cleared.')));
    form.append(field,controls);form.addEventListener('submit',e=>{
      e.preventDefault();
      if(field.value.trim())void sync({action:'focus',topic:field.value.trim(),seconds:Number(duration.value)},'Focus saved for upcoming reviews.');
    });
    section.append(form);
    return section;
  }
  const reactions={more:'More like this',different:'Different angle',pass:'Pass'};
  function feedback(){
    const box=node('section');box.append(node('h3','What you shared'));
    if(state.filing)box.append(hint('Shared exercises stay in Knowledge. Forget removes the matching generated note. Notes you edit yourself are kept.'));
    box.append(hint('Only your last 12 reactions are kept here. Up to six recent choices guide Curiosity, Brainstorm and OB1. They don’t authorize actions.'));
    if(!state.responses.length)box.append(hint('No reactions saved.'));
    for(const r of state.responses){
      const item=node('article'),select=node('select');
      select.setAttribute('aria-label','Reaction to '+r.title);
      for(const [key,label] of Object.entries(reactions))select.add(new Option(label,key));
      select.value=r.answer;
      item.append(node('b',r.title),hint([r.topic,r.choice,...(r.priorities||[]).map(p=>p.label+' '+p.weight+'/10')].filter(Boolean).join(' · ')));
      const link=knowledgeLink(r);
      if(link)item.append(link);
      item.append(row(select,button('Update',()=>void sync({action:'revise',id:r.id,answer:select.value},'Reaction changed.')),
        button('Forget',()=>void sync({action:'forget',id:r.id},'Removed from future review context.'))));
      if(r.answer!=='pass'){
        const concept=JSON.stringify([r.topic,r.title,r.choice].filter(Boolean));
        const draft=instruction=>stage(instruction+' Use this idea as context only. '+concept);
        item.append(row(button('Teach me',()=>draft('Teach me this with a worked example and a short hands-on exercise.')),button('Develop idea',()=>draft('Develop this into a concrete next step.')),
          button('Research',()=>draft('Research this idea and summarize useful findings.')),
          button('Build an app',()=>draft('Prepare a small private Canvas app based on this idea.')),
          button('Create image',()=>draft('Create an original illustration based on this idea.'))));
        item.append(hint('These actions prepare a message for review in Chat.'));
      }
      box.append(item);
    }
    return box;
  }
  // Use the real sections so a preview never duplicates inputs or runs an action.
  // Only IDs, collapse choices and spacing can be sent to the server.
  function mountHome(host,s,kind,sections){
    let saved=s.home;
    if(!saved||saved.kind!==kind||s.cid!==current()||s.owner!==owner||s.agent!==agent||!s.scope)return;
    const labels=kind==='education'
      ?{continue:'Continue learning',examples:'Quick start',exercises:'My exercises',delivery:'Activity'}
      :kind==='curiosity'?{focus:'Current focus',activities:'Automatic activities',goal:'Learning goal',feedback:'What you shared'}
      :{workspace:'Workspace',activity:'Activity',drafts:'Start in Chat',preferences:'Preferences'};
    const valid=l=>l&&typeof l.compact==='boolean'&&Array.isArray(l.order)&&l.order.length===Object.keys(labels).length
      &&l.order.every(id=>Object.hasOwn(labels,id))&&new Set(l.order).size===l.order.length
      &&Array.isArray(l.collapsed)&&l.collapsed.length<l.order.length&&new Set(l.collapsed).size===l.collapsed.length&&l.collapsed.every(id=>l.order.includes(id));
    if(!valid(saved.layout)||!valid(saved.defaults))return;
    const dialog=host.closest('dialog');
    const wrap=node('div','','vp3-home'),bar=node('div','','vp3-home-bar'),editor=node('div','','vp3-home-edit');
    const canvas=node('div','','vp3-home-cards'),status=node('p','','vp3-d-status');
    status.setAttribute('role','status');
    let draft,op='save',saving=false,editing=false,conflict=false;
    const live=()=>wrap.isConnected&&host.contains(wrap)&&dialog.open&&s.cid===current();
    const scope=s.scope;
    const title=kind==='education'?'Education':kind==='curiosity'?'Curiosity':s.title;
    const edit=button('Customize',()=>begin());
    edit.setAttribute('aria-label','Customize '+title);
    bar.append(node('strong','My layout'),edit);
    editor.hidden=true;wrap.append(bar,status,editor,canvas);host.append(wrap);
    function arrange(l){
      canvas.classList.toggle('is-compact',l.compact);
      const nodes=[];
      for(const id of l.order){
        const section=sections[id];
        if(!section)continue;
        delete section.dataset.homeSection;
        let item=section;
        if(l.collapsed.includes(id)){
          item=node('details','','vp3-home-fold');item.append(node('summary',labels[id]),section);
        }
        item.dataset.homeSection=id;nodes.push(item);
      }
      canvas.replaceChildren(...nodes);
    }
    const clone=l=>({order:[...l.order],collapsed:[...l.collapsed],compact:l.compact});
    const same=(a,b)=>a.compact===b.compact&&a.order.every((id,i)=>b.order[i]===id&&a.collapsed.includes(id)===b.collapsed.includes(id));
    function finish(message=''){
      editing=false;bar.hidden=false;editor.hidden=true;editor.replaceChildren();canvas.inert=false;
      arrange(saved.layout);status.textContent=message;edit.focus({preventScroll:true});reveal();
    }
    function reveal(){
      const head=dialog.querySelector('header');
      dialog.scrollTop+=wrap.getBoundingClientRect().top-head.getBoundingClientRect().bottom;
    }
    function begin(){
      if(!live()||saving)return;
      editing=true;conflict=false;bar.hidden=true;editor.hidden=false;canvas.inert=true;
      draft=clone(saved.layout);op='save';status.textContent='';draw();reveal();
      editor.querySelector('h3').focus({preventScroll:true});
    }
    function draw(focus=''){
      arrange(draft);editor.replaceChildren();
      const titleEl=node('h3','Customize '+title);titleEl.tabIndex=-1;
      const list=node('ol','','vp3-home-list');
      function change(l,operation,key){
        if(!live()||saving)return;
        draft=clone(l);op=operation;
        if(!conflict)status.textContent='';
        draw(key);
      }
      draft.order.forEach((id,index)=>{
        const entry=node('li'),label=node('label'),check=node('input'),text=node('span',labels[id]);
        check.type='checkbox';check.checked=!draft.collapsed.includes(id);
        check.disabled=check.checked&&draft.collapsed.length===draft.order.length-1;
        check.dataset.key=id;
        check.setAttribute('aria-label','Expand '+labels[id]+' on open');
        check.addEventListener('change',()=>{
          const collapsed=check.checked?draft.collapsed.filter(v=>v!==id):[...draft.collapsed,id];
          change({...draft,collapsed},'save',id);
        });
        label.append(check,text);entry.append(label);
        for(const offset of [-1,1]){
          const to=index+offset,direction=offset<0?'up':'down',key=id+'-'+direction;
          const move=button(offset<0?'↑':'↓',()=>{
            const order=[...draft.order];[order[index],order[to]]=[order[to],order[index]];
            change({...draft,order},'save',key);
          });
          move.disabled=to<0||to>=draft.order.length;move.dataset.key=key;
          move.setAttribute('aria-label','Move '+labels[id]+' '+direction);entry.append(move);
        }
        list.append(entry);
      });
      const density=node('label'),compact=node('input');compact.type='checkbox';compact.checked=draft.compact;
      compact.dataset.key='compact';compact.addEventListener('change',()=>change({...draft,compact:compact.checked},'save','compact'));
      density.append(compact,node('span','Compact spacing'));
      const tools=row();
      if(saved.previous&&valid(saved.previous))tools.append(button('Undo last save',()=>change(saved.previous,'undo','apply')));
      tools.append(button('Reset to defaults',()=>change(saved.defaults,'reset','apply')));
      const apply=button(({save:'Save layout',undo:'Restore layout',reset:'Save defaults'})[op],()=>void commit(op),'vp3-d-primary');
      apply.disabled=conflict||same(draft,saved.layout);apply.dataset.key='apply';
      const actions=row(apply,button('Cancel',()=>finish()));
      if(conflict)actions.prepend(button('Reload layout',()=>void commit('load'),'vp3-d-primary'));
      editor.append(titleEl,hint('Move sections up or down. Uncheck a section to start it collapsed. Leave at least one expanded.'),list,density,tools,
        hint('This layout follows this agent across your devices. Your activities and permissions stay the same.'),actions,
        node('strong','Preview','vp3-home-caption'));
      if(focus){
        const controls=[...editor.querySelectorAll('[data-key]')];
        const target=controls.find(c=>c.dataset.key===focus&&!c.disabled)||controls.find(c=>focus.startsWith(c.dataset.key)&&!c.disabled)||titleEl;
        target.focus({preventScroll:true});
      }
    }
    async function commit(operation){
      if(saving||!live()||!editing)return;
      const reload=operation==='load';
      if(!reload&&(conflict||same(draft,saved.layout)))return;
      saving=true;editor.inert=true;status.textContent=reload?'Loading…':'Saving…';
      const req=new AbortController(),limit=setTimeout(()=>req.abort(),15000);
      try{
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
          headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
          body:JSON.stringify({action:'personal_home',owner,agent,cid:s.cid,scope,csrf_token:csrf,kind,operation,
            stamp:saved.stamp,home_revision:saved.revision,...(operation==='save'?{layout:draft}:{})})});
        const data=await response.json();
        if(!live())return;
        const result=data.state,next=result?.home;
        if(!response.ok||data.ok!==true||result?.owner!==owner||result.agent!==agent||result.cid!==current()||result.scope!==scope
          ||next?.kind!==kind||!valid(next.layout)||!valid(next.defaults)||!Number.isSafeInteger(next.revision)||next.revision<saved.revision||!next.stamp
          ||!reload&&(next.revision!==saved.revision+1||!same(next.layout,draft)))throw Error('unconfirmed');
        saved=s.home=next;finish(reload?'Latest layout loaded.':'Layout saved for this agent.');
      }catch{
        if(!live())return;
        conflict=true;
        status.textContent='Could not confirm this layout. Reload the saved version before trying again.';
        draw();reveal();
      }finally{
        clearTimeout(limit);editor.inert=false;saving=false;
      }
    }
    editor.addEventListener('keydown',event=>{
      if(event.key==='Escape'&&!saving){event.preventDefault();finish();}
    });
    arrange(saved.layout);
  }
  function render(status){
    notice.textContent=status;content.replaceChildren();
    heading.textContent=activityOnly?'Learning exercise':'Focus & Curiosity';
    if(activityOnly&&state.trial){
      content.append(activeCard(state.trial));panel.scrollTop=0;return;
    }
    if(state.trial){
      const t=state.trial;
      const post=t.message_id&&thread.querySelector(postSelector+'[data-chat-message-id="'+t.message_id+'"]');
      if(!post)content.append(activeCard(t));
      else{
        const entry=node('section');entry.append(node('h3',t.activity.title),
          t.presentation==='inline'?button('Show in Chat',()=>{panel.close();post.scrollIntoView({block:'center'});}):
          button('Open activity',()=>{activityOnly=true;render('');}));
        content.append(entry);
      }
    }
    const focus=focusSection();content.append(focus);
    const controls=node('section');
    controls.append(node('h3','Curiosity'),hint(state.paused?'Activities are paused.':'Your agent can design a calculation, visual, comparison or what-if during normal background reviews. At most one new activity a day. No response is required.'),
      hint('Curiosity draws on your private Chat and permitted specialist activity. You can optionally correct the direction here.'),
      button(state.paused?'Resume activities':'Pause activities',()=>void sync({action:state.paused?'resume':'pause'},state.paused?'Activities resumed.':'Activities paused.')));
    const override=node('details');override.append(node('summary',state.goal?'Learning goal · '+state.goal:'Suggest a different learning goal'));
    const field=node('input');field.setAttribute('aria-label','Optional learning goal');field.placeholder='What would you like to learn?';field.maxLength=120;field.value=state.goal||'';
    const saveGoal=button('Save goal',()=>{if(field.value.trim())void sync({action:'goal',topic:field.value.trim()},'Your goal will guide the next review.');});
    const options=row(saveGoal);
    if(state.goal)options.append(button('Use Chat & specialists',()=>void sync({action:'clear_goal'},'Back to learning from your activity.')));
    override.append(field,options);controls.append(override);
    const responses=feedback();content.append(controls,responses);
    if(state.home){
      const goal=node('section');goal.append(node('h3','Learning goal'));
      mountHome(content,state,'curiosity',{focus,activities:controls,goal,feedback:responses});
      if(goal.isConnected){
        override.remove();
        goal.append(hint('Set a goal or let your agent learn from Chat and specialist activity.'),field,options);
      }
    }
    panel.scrollTop=0;
  }
  window.addEventListener('stonefellow:chat-context-changing',clear);
  window.addEventListener('vp3:chat-context-ready',()=>{clear();void sync();});
  window.addEventListener('vp3:participant-selection-changed',()=>{clear();if(current())void sync();});
  window.addEventListener('vp3:chat-canvas-view-changed',updateBar);
  window.addEventListener('pagehide',clear);
  document.addEventListener('visibilitychange',()=>{if(document.hidden){clearTimeout(timer);}else if(!panel.open)void sync();});
  panel.addEventListener('close',()=>{if(panel.open)return;activityOnly=false;content.replaceChildren();if(!busy&&current())void sync();});
  function imageControls(caption,scope,generation,asset,isLive){
    const valid=()=>state&&!state.paused&&scope.cid===current()&&state.cid===scope.cid&&scope.owner===owner&&scope.agent===agent
      &&scope.binding===binding&&generation.conversation_id===scope.cid&&isLive();
    if(!valid())return;
    const box=node('details','','vp3-d-image'),summary=node('summary','What caught your eye?');
    const select=node('select');select.setAttribute('aria-label','Image reaction');
    for(const [id,text] of [['','Choose one'],['subject','Subject'],['style','Style'],['palette','Colors'],['composition','Composition'],['none','Pass']]){
      select.add(new Option(text,id));
    }
    const status=node('span');status.setAttribute('role','status');
    const share=button('Share with Curiosity',async()=>{
      if(!valid()||busy||!select.value||!box.isConnected)return;
      share.disabled=true;select.disabled=true;status.textContent='Saving…';
      const saved=await sync({action:'image_reaction',generation:generation.id,asset,aspect:select.value});
      if(!box.isConnected||!isLive())return;
      status.textContent=saved?'Saved. Edit or forget under Focus & Curiosity.':'Could not confirm. Reopen the image to check.';
      select.disabled=false;share.disabled=!valid();
    });
    share.disabled=true;select.addEventListener('change',()=>{share.disabled=!select.value;status.textContent='';});
    box.append(summary,hint('Share only the image title and your choice. The prompt and image stay here.'+(state.filing?' A private note is saved in Knowledge.':' Knowledge saving is unavailable.')),select,share,status);caption.append(box);
  }
  // Each example prepares a draft through Chat's existing composer guard.
  // Never interpret a display name, activity or saved layout as a command.
  let updateReviews=()=>{},updateEveryday=()=>{};
  function installDirectory(){
    const examples={
      production:[['Plan a shoot','Outline a shot list for a one-minute product demo.'],['Check production needs','Help me identify missing assets for my next production.']],
      tasks:[['Review saved tasks','List saved Brain tasks'],['Pick a priority','Which of my open tasks should I tackle first today, and why?']],
      planning:[['Review my calendar','Do I have any events on my calendar?'],['Find focus time','Suggest a free hour for focused work this week.']],
      research:[['Compare sources','Find two reliable sources on a topic I choose and compare their evidence.'],['Frame a question','Help me turn my current project into a focused research question.']],
      brainstorm:[['Explore an idea','Brainstorm three ways to make my weekly planning easier.'],['Challenge an assumption','Help me identify and test one assumption behind my latest idea.']],
      profile:[['Draft an introduction','Help me draft a short introduction for my public Profile.'],['Review visibility','Help me decide what information to share on my public Profile.']],
      media:[['Listen to music','Play some music'],['Find a video','Search YouTube for a short live acoustic performance']],
      gmail:[['Check urgent email','Any urgent emails today?'],['Review replies','Which recent emails are still waiting for my reply?']],
      github:[['Review pull requests','Summarize the open pull requests in my connected repository.'],['Review checks','Which checks need attention on my latest pull request?']],
      coding:[['Build a checklist','/build Make a private checklist with three sample tasks and a progress bar.'],['Plan a test','Help me write a regression test for the issue I describe next.']],
      'app-suggestions':[['Find an opportunity','Which repeated task could I simplify with a small app?'],['Scope an app','Sketch the smallest useful version of my latest app idea.']],
      transcripts:[['Find decisions','Summarize the decisions in my latest approved transcript.'],['Find follow-ups','List action items and owners from my latest approved transcript.']],
      video:[['Plan a rough cut','Suggest a rough cut for my selected footage.'],['Pick highlights','Help me choose three highlights for a short video.']],
      'image-generator':[['Draft a concept','Suggest three distinct visual concepts for my current project.'],['Try a prompt','Generate a square image of a desert observatory under a starry sky.']],
      annotation:[['Review a passage','What should I look for when reviewing this passage?'],['Find open questions','List unresolved questions in my recent annotations.']],
      canvas:[['Find a project','Show my saved Canvas projects.'],['Plan an edit','Help me plan a small improvement to my current Canvas app.']],
      mission:[['Plan a mission','Help me turn my current goal into a mission with a measurable outcome.'],['Review progress','Summarize progress and blockers on my active missions.']],
      'connected-sites':[['Review sites','Summarize recent activity on my connected sites.'],['Plan an update','Help me plan an update for one connected site.']],
      advertising:[['Plan an ad','Help me define an audience and budget for a product ad.'],['Review results','Which of my advertising campaigns needs attention?']],
      marketing:[['Define an audience','Help me define the audience for my next campaign.'],['Draft a brief','Draft a campaign brief for a product I choose.']],
      hardware:[['Design a device','Help me design a device. Ask about its intended use, budget and constraints, then compare the supported kits.'],['Review a build','Help me review a hardware build. Ask for the saved revision, then separate component gaps, SDK work and physical checks.']],
      commerce:[['Review orders','Which recent orders need my attention?'],['Review a product','Help me review a product listing for missing details.']],
      eyes:[['Review a screenshot','Help me understand a screenshot I choose to share.'],['Check sharing','Explain how to share just one area of my screen.']],
      location:[['Review alerts','List my arrival alerts'],['Plan a check-in','Help me choose when to use an arrival reminder.']],
      development:[['Propose a change','/develop Outline a clearer empty state for the Missions panel.'],['Plan validation','Suggest acceptance tests for my next Agent workflow change.']]
    };
    const native={
      operator:()=>window.VP3PhoneWorkspaceV1?.openOperator?.(launcher),
      education:()=>window.VP3Education?.open?.(),
      curiosity:()=>open()
    };
    const reports=new Set(['tasks','planning','research','coding','media','mission','brainstorm','annotation','marketing','video']);
    const launcher=button('Specialists',start,'vp3-specialists-open');
    launcher.setAttribute('aria-haspopup','dialog');launcher.setAttribute('aria-label','My specialists');
    bar.append(launcher);
    let active=null,participant=0,reviews=[];
    const number=node('span','','vp3-monitor-count');
    launcher.append(number);
    updateReviews=items=>{
      const cid=current(),scope=state?.scope;
      reviews=!participant&&scope&&cid===state?.cid?items.filter(r=>r&&typeof r.kind==='string'&&
        (Object.hasOwn(examples,r.kind)||Object.hasOwn(native,r.kind))):[];
      number.textContent=reviews.length?String(reviews.length):'';
      const summary=reviews.length?reviews.length+' learning '+(reviews.length===1?'review':'reviews')+' waiting':'';
      launcher.title=summary;launcher.setAttribute('aria-description',summary);
      const keep=new Set();
      const report=state?.improvement_post;
      if(!participant&&scope&&cid===state?.cid&&Number.isSafeInteger(report)&&report>0){
        const post=thread.querySelector('[data-chat-message-role="assistant"][data-chat-conversation-id="'+cid+'"][data-chat-message-id="'+report+'"]');
        if(post){
          let link=post.querySelector('.vp3-improvement-open');
          if(!link){
            link=button('Review improvements',()=>{
              if(current()===cid&&state?.scope===scope&&state.improvement_post===report)start({improvements:true});
            },'vp3-guided-review vp3-monitor-open vp3-improvement-open');
            (post.querySelector('.message-body')||post).append(link);
          }
          keep.add(link);
        }
      }
      for(const r of reviews){
        if(!Number.isSafeInteger(r.message_id)||r.message_id<1)continue;
        const post=thread.querySelector('[data-chat-message-role="assistant"][data-chat-conversation-id="'+cid+'"][data-chat-message-id="'+r.message_id+'"]');
        if(!post)continue;
        let link=post.querySelector('.vp3-monitor-open');
        if(!link){
          link=button('Review suggested change',()=>{
            if(current()===cid&&state?.scope===scope&&reviews.some(n=>n.kind===r.kind&&n.message_id===r.message_id))
              start({kind:r.kind,reply:0});
          },'vp3-guided-review vp3-monitor-open');
          (post.querySelector('.message-body')||post).append(link);
        }
        keep.add(link);
      }
      thread.querySelectorAll('.vp3-monitor-open').forEach(n=>{if(!keep.has(n))n.remove();});
    };
    function reviewChanged(kind,outcomes,phase){
      const next=reviews.filter(r=>r.kind!==kind);
      if(phase==='learning'&&outcomes.monitor?.attention)next.push({kind,message_id:outcomes.monitor.post});
      updateReviews(next);
    }
    // Listen only after an explicit guided draft. A generic update or an adjacent
    // message cannot receive the control unless the server verifies the pair.
    let recentSerial=0,recentTimer=0;
    const everydayName=kind=>kind.split('-').map(w=>w.charAt(0).toUpperCase()+w.slice(1)).join(' ');
    updateEveryday=rows=>{
      ++recentSerial;
      const cid=current(),scope=state?.scope;
      const keep=new Set();
      if(Array.isArray(rows)&&!participant&&scope&&cid===state?.cid){
        for(const r of rows){
          if(!r||!Number.isSafeInteger(r.reply)||r.reply<1||
              !(Object.hasOwn(examples,r.kind)||Object.hasOwn(native,r.kind)))continue;
          const post=thread.querySelector('[data-chat-message-role="assistant"][data-chat-conversation-id="'+cid+'"][data-chat-message-id="'+r.reply+'"]');
          if(!post)continue;
          let b=post.querySelector('.vp3-everyday');
          if(!b){
            b=button('',()=>{
              if(!participant&&current()===cid&&state?.scope===scope&&post.contains(b))
                start({kind:r.kind,reply:r.change?0:r.reply,focus:r.focus||''});
            },'vp3-guided-review vp3-everyday');
            (post.querySelector('.message-body')||post).append(b);
          }
          b.textContent=(r.change?'Review change':'Why this reply?')+' · '+everydayName(r.kind);
          keep.add(b);
        }
      }
      thread.querySelectorAll('.vp3-everyday').forEach(b=>{if(!keep.has(b))b.remove();});
    };
    async function everyday(operation='recent',fields={}){
      const cid=current(),scope=state?.scope;
      if(!cid||participant||state?.cid!==cid||!scope)return;
      const seq=operation==='recent'?++recentSerial:0;
      const ctl=new AbortController(),limit=setTimeout(()=>ctl.abort(),10000);
      try{
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:ctl.signal,
          headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
          body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation,...fields})});
        if(!seq||seq!==recentSerial)return;
        if(!response.ok){updateEveryday([]);return;}
        const {ok,state:s}=await response.json();
        if(seq===recentSerial&&ok&&s?.cid===cid&&current()===cid&&s.agent===agent&&s.owner===owner&&
            s.scope===scope&&state?.scope===scope)updateEveryday(s.recent);
      }catch{/* The learning screen can reload the same evidence. */}
      finally{clearTimeout(limit);}
    }
    window.addEventListener('vp3:learning-play-start',event=>{
      const d=event.detail;
      if(d?.cid!==current()||d.agent!==agent||d.owner!==owner||participant||!Number.isSafeInteger(d.reply)||
          !Number.isSafeInteger(d.play)||!/^[0-9a-f]{32}$/.test(d.action))return;
      void everyday('playback',{play:d.play,reply:d.reply,play_action:d.action});
    });
    let pending=null;
    function clearReview(){
      clearTimeout(recentTimer);updateEveryday([]);
      pending=null;updateReviews([]);
      thread.querySelectorAll('.vp3-guided-review').forEach(n=>n.remove());
    }
    window.addEventListener('vp3:chat-message-persisted',async event=>{
      const ticket=pending,post=event.detail?.element,id=Number(post?.dataset?.chatMessageId);
      if(state?.improvement_post===id||reviews.some(r=>r.message_id===id))updateReviews(reviews);
      // Coalesce history rendering into one bounded, read-only request.
      if(!participant&&event.detail.agentId===agent&&Number(event.detail.conversationId)===current()&&
          post?.dataset.chatMessageRole==='assistant'&&state?.scope){
        clearTimeout(recentTimer);
        recentTimer=setTimeout(()=>void everyday(),240);
      }
      if(!ticket||ticket.expires<Date.now()||ticket.cid!==current()||ticket.scope!==state?.scope||
        participant||event.detail.agentId!==agent||Number(event.detail.conversationId)!==ticket.cid||
        !Number.isSafeInteger(id)||id<=ticket.floor||post.dataset.chatMessageRole!=='assistant'||
        Number(post.dataset.chatConversationId)!==ticket.cid||ticket.seen.has(id)||ticket.seen.size>=4)return;
      ticket.seen.add(id);
      const ctl=new AbortController(),limit=setTimeout(()=>ctl.abort(),10000);
      try{
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:ctl.signal,
          headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
          body:JSON.stringify({owner,agent,cid:ticket.cid,scope:ticket.scope,csrf_token:csrf,action:'specialist_learning',operation:'open',kind:ticket.kind})});
        if(!response.ok)return;
        const data=await response.json(),s=data.state,l=s?.learning;
        if(!data.ok||pending!==ticket||!thread.contains(post)||participant||current()!==ticket.cid||s?.cid!==ticket.cid||
          s.scope!==state?.scope||s.scope!==ticket.scope||s.owner!==owner||s.agent!==agent||l?.stamp!==ticket.stamp||
          l.kind!==ticket.kind||l.prefix!==ticket.prefix||!l.replies.some(r=>r.reply===id&&!r.choice))return;
        pending=null;reviewChanged(l.kind,l.outcomes,l.phase);
        const b=button('Rate this reply',()=>{
          if(ticket.cid===current()&&ticket.scope===state?.scope)start({kind:ticket.kind,reply:id});
        },'vp3-guided-review');
        (post.querySelector('.message-body')||post).append(b);
      }catch{/* The same rating is always available from Specialists. */}
      finally{clearTimeout(limit);}
    });

    window.addEventListener('vp3:participant-task-context',event=>{
      participant=Number(event.detail?.participant_id)||0;
      launcher.hidden=!!participant;if(participant){clearReview();active?.close();}
    });
    window.addEventListener('vp3:chat-specialists-changed',()=>active?.refresh());
    window.addEventListener('vp3:specialist-management-updated',event=>{
      if(event.detail?.ownerBinding===window.STONEFELLOW_SPECIALIST_MANAGEMENT?.ownerBinding){
        updateEveryday([]);updateReviews([]);active?.check(event.detail?.state);
      }
    });
    function start(target=null){
      const cid=current(),scope=state?.scope;
      if(active||participant||!cid||cid!==state?.cid||!scope||bar.hidden)return;
      const modal=node('dialog','','vp3-discovery vp3-specialist-homes'),head=node('header'),title=node('h2','My specialists');
      title.id='vp3-specialists-title';modal.setAttribute('aria-labelledby',title.id);
      let dashboard=null;
      const leave=()=>!dashboard||dashboard.leave();
      let returnToOverview=false;
      const back=button('Back',()=>{if(leave())void load(null,'',returnToOverview);}),close=button('Close',()=>{if(leave())modal.close();});
      modal.addEventListener('cancel',e=>{if(!leave())e.preventDefault();});
      const status=node('div','','vp3-d-status'),body=node('div');
      back.hidden=true;status.setAttribute('role','status');
      head.append(back,title,close);modal.append(head,status,body);document.body.append(modal);
      let directory=null,request=null,query='',activity=null,chosen='',timer=0;
      const visible=()=>modal.open&&modal.isConnected&&!participant&&current()===cid&&state?.scope===scope&&state.cid===cid;
      function check(roster){
        if(!visible()){modal.close();return;}
        if(!directory)return;
        const rows=roster?.ready&&Array.isArray(roster.specialists)?roster.specialists.filter(r=>r.allowed&&r.rail_visible):[];
        if(rows.length!==directory.items.length||directory.items.some(item=>!rows.some(r=>
          item.id===r.id&&item.name===r.display_name&&item.mode===r.activity_mode)))modal.close();
      }
      active={close:()=>modal.close(),refresh,check};
      modal.addEventListener('close',()=>{
        dashboard?.dispose();clearTimeout(timer);request?.abort();active=null;modal.remove();
      },{once:true});
      modal.showModal();void load();
      function handoff(fn){
        if(!visible()||request||!leave())return;
        if(fn()===false){status.textContent='This workspace is unavailable right now. Try again shortly.';modal.scrollTop=0;return;}
        modal.close();
      }
      function settings(id=''){handoff(()=>window.VP3SpecialistManagement?.open?.(id)===true);}
      const mode=item=>item.mode==='proactive'?'Proactive':'On request';
      function renderList(focusId){
        const tools=node('div','','vp3-directory-tools'),search=node('input');
        search.type='search';search.autocomplete='off';search.placeholder='Search specialists';search.value=query;
        search.setAttribute('aria-label','Search specialists');
        tools.append(search,button('Improvements',()=>void improvements()),button('Learning dashboard',()=>void load(null,'',true)),button('Manage specialists',()=>settings()));
        const list=node('div','','vp3-directory-list');
        body.replaceChildren(tools);
        const count=reviews.filter(r=>directory.items.some(i=>i.id===r.kind)).length;
        if(count)body.append(button(count+(count===1?' approach needs review':' approaches need review'),
          ()=>void load(null,'','decline'),'vp3-monitor-jump'));
        body.append(list);
        if(!directory.editable)status.textContent='Update VP3 to change your pins.';
        const draw=()=>{
          list.replaceChildren();
          const term=query.trim().toLocaleLowerCase();
          const filtered=directory.items.filter(i=>(i.label+' '+i.name).toLocaleLowerCase().includes(term));
          const pinned=directory.pins.map(id=>filtered.find(i=>i.id===id)).filter(Boolean);
          const rest=filtered.filter(i=>!directory.pins.includes(i.id)).sort((a,b)=>a.name.localeCompare(b.name));
          if(!filtered.length)list.append(hint(term?'No matches. Try another name.':'No active specialists. Open Manage specialists to review access.'));
          for(const [label,items] of [['Pinned',pinned],[term?'Matches':pinned.length?'More specialists':'All specialists',rest]]){
            if(!items.length)continue;
            list.append(node('h3',label));
            for(const item of items){
              const id=item.id,on=directory.pins.includes(id);
              const entry=node('div','','vp3-directory-entry'),go=button('',()=>{
                if(Object.hasOwn(native,id)){
                  if(id==='operator'&&!window.VP3PhoneWorkspaceV1?.openOperator||id==='education'&&!window.VP3Education?.open){
                    status.textContent='This specialist is still loading. Try again shortly.';modal.scrollTop=0;return;
                  }
                  handoff(native[id]);
                }else void load(item);
              },'vp3-directory-go');
              const name=item.name===item.label?item.name:item.name+' · '+item.label;
              go.setAttribute('aria-label','Open '+name);
              go.append(node('strong',name),node('small',mode(item)));
              const pin=button(on?'Unpin':'Pin',()=>void load(null,id),'vp3-directory-pin');
              pin.setAttribute('aria-label',(on?'Unpin ':'Pin ')+name);pin.setAttribute('aria-pressed',String(on));
              const learning=button('Learning',()=>openLearning(item),'vp3-directory-learn');
              learning.setAttribute('aria-label','Learning for '+name);
              pin.disabled=!directory.editable;entry.dataset.specialist=id;entry.append(go,learning,pin);list.append(entry);
              if(id===focusId)(chosen?go:pin).focus();
            }
          }
          refresh();
        };
        search.addEventListener('input',()=>{query=search.value;draw();});draw();
        if(!focusId)close.focus({preventScroll:true});
      }
      function observed(){
        const rows=window.VP3ChatSpecialists?.snapshot?.({includeResults:true,includeSpecialist:true})||[];
        return rows.filter(r=>r.specialistId&&!r.key.endsWith(':managed')&&(!r.expiresAt||r.expiresAt>Date.now()));
      }
      function refresh(){
        clearTimeout(timer);
        if(!visible()){modal.close();return;}
        if(!directory||request)return;
        const latest=observed();
        const expiry=Math.min(...latest.filter(r=>r.expiresAt).map(r=>r.expiresAt));
        if(Number.isFinite(expiry))timer=setTimeout(refresh,Math.max(1,Math.min(2147483647,expiry-Date.now()+1)));
        if(!activity){
          for(const entry of body.querySelectorAll('[data-specialist]')){
            const id=entry.dataset.specialist,report=latest.find(r=>r.specialistId===id);
            const small=entry.querySelector('small');
            small.textContent=report?.status||mode(directory.items.find(i=>i.id===id));
            small.classList.toggle('is-current',!!report?.status);
          }
          return;
        }
        const report=latest.find(r=>r.specialistId===chosen);
        const text=JSON.stringify(report||null);
        if(text===activity.last)return;
        activity.last=text;
        const hadFocus=activity.contains(document.activeElement);
        activity.replaceChildren(node('h3','Activity'));
        if(!report)activity.append(hint('No current activity reported in this Chat.'));
        else{
          activity.append(node('strong',report.title||report.status||report.label),
            hint([report.title&&report.status,report.detail].filter(Boolean).join(' · ')));
          if(report.canView)activity.append(button(report.viewLabel||'View activity',()=>{
            if(!observed().some(r=>r.key===report.key&&r.specialistId===chosen&&r.canView)){refresh();return;}
            handoff(()=>window.VP3ChatSpecialists?.view?.(report.key)===true);
          }));
        }
        if(hadFocus)(activity.querySelector('button')||activity).focus({preventScroll:true});
      }
      function showStrategies(data,focus){
        const host=node('div','','vp3-methods');
        const send=(decision,item,extra={},anchor=null)=>void strategies({decision,revision:data.revision,
          ...(!['inspect','draft'].includes(decision)?{confirmed:true}:{}),
          ...(item?{token:item.token,...(item.id?{id:item.id}:{kind:item.kind})}:{}),...extra},anchor);
        const reload=button('Refresh',()=>void strategies());
        const intro=node('section','','vp3-method-intro');
        const summary=node('div','','vp3-method-counts');
        const saved=data.methods.filter(m=>m.saved).length;
        for(const [n,label] of [[saved,'Saved'],[data.trials.filter(t=>['trial','rate','review'].includes(t.stage)).length,'Testing'],
          [data.trials.filter(t=>t.stage==='kept').length,'In use']]){
          const cell=node('div');cell.append(node('strong',String(n)),node('span',label));summary.append(cell);
        }
        intro.append(node('small','PRIVATE TO THIS AGENT'),summary,
          hint('Share a method without sharing messages or phone details. Each specialist tests its own version.'),
          row(button('Improvements',()=>void improvements()),reload));
        host.append(intro);body.replaceChildren(host);
        const card=()=>node('section','','vp3-method-card');
        const label=(text)=>node('small',text,'vp3-method-label');
        if(data.trials.length)host.append(node('h3','Specialist comparisons'));
        const stages={trial:'Testing',rate:'Needs your rating',review:'Ready for review',kept:'Approved',restored:'Original restored',
          ended:'Test complete',suspended:'On hold'};
        for(const t of data.trials){
          const part=card();part.dataset.role=t.kind;part.dataset.stage=t.stage;
          part.append(label(stages[t.stage]),node('h4',t.name));
          if(t.title)part.append(hint(t.from+' · '+t.title));
          part.append(node('p',t.next));
          if(t.counts){
            const scores=node('div','','vp3-method-scores');
            for(const [arm,caption] of [['A','Original'],['B','Adapted']]){
              const [ok,total]=t.counts[arm],box=node('div');
              box.append(node('small',arm+' · '+caption),node('strong',ok+' / '+total),node('span','helpful'));scores.append(box);
            }
            part.append(scores);
            if(t.watch[1])part.append(node('p','Since approval · '+t.watch.join('/')+' helpful'));
            const evidence=node('details');evidence.append(node('summary','Review evidence'),
              node('p','A · '+t.baseline),node('p','B · '+t.cue),node('p',t.wins+' wins for B · '+t.losses+' for A · '+t.ties+' ties'),
              hint(t.confidence+' confidence from '+t.pairs+' pairs. '+(t.pairs?'95% Wilson range for B wins · '+t.interval.join('–')+'%. ':'')+
                'Keeping B requires at least six complete pairs and a lower bound above 50%. Two consecutive negative B ratings restore A.'));
            if(['review','trial','rate'].includes(t.stage))evidence.append(hint('Comparison ends '+new Date(t.until*1000).toLocaleDateString()+' or after 12 pairs.'));
            part.append(evidence);
          }
          if(t.pending&&['kept','rate'].includes(t.stage)){
            const answer=node('div','','vp3-method-answer');answer.hidden=true;
            const read=button('Read reply',()=>send('inspect',t,{},answer));
            part.append(hint('Reply · '+new Date(t.pending.at).toLocaleString()),read,answer,
              row(button('Helpful',()=>send('rate',t,{helpful:true}),'vp3-d-primary'),
                button('Needs changes',()=>send('rate',t,{helpful:false}))));
          }
          const actions=[];
          if(t.stage==='review')actions.push(button('Approve strategy',()=>{
            if(window.confirm('Keep this approach for matching '+t.name+' requests? Other specialists will stay unchanged.'))send('keep',t);
          },'vp3-d-primary'));
          if(t.available){
            const draft=node('details'),input=node('textarea');
            draft.append(node('summary',t.stage==='kept'?'Use in Chat':t.stage==='review'?'Continue testing':'Try in Chat'),
              hint('Start a matching request with “'+t.prefix.trim()+'”. Review your draft in Chat before sending.'));
            input.rows=3;input.placeholder='What do you need help with?';input.setAttribute('aria-label','Request for '+t.name);
            input.maxLength=1400;
            const prepare=button('Prepare Chat draft',()=>send('draft',t,{},input),'vp3-d-primary');
            prepare.disabled=true;input.addEventListener('input',()=>{prepare.disabled=!input.value.trim();});
            draft.append(input,row(prepare));part.append(draft);
          }
          actions.push(button(['restored','ended','suspended'].includes(t.stage)?'Clear comparison':'Stop and restore',()=>{
            if(window.confirm('Remove this comparison and its ratings for '+t.name+'? Your original approach will stay in use.'))send('stop',t);
          }));
          part.append(row(...actions));host.append(part);
        }
        if(data.methods.length)host.append(node('h3','Proven methods'));
        else host.append(node('h3','No methods available yet'),hint('Approve a project strategy after a successful A/B test or share a proven response preference from a specialist’s learning review.'));
        for(const m of data.methods){
          const block=card();block.dataset.method=m.id;
          const remove=button('Remove method',()=>{
            if(window.confirm('Remove the saved method and end its comparisons? The original approval will stay unchanged.'))send('remove',m);
          });
          if(m.unavailable){
            block.append(label('On hold'),node('h4','Source unavailable'),hint('Check specialist access and the original approval.'),row(remove));
            host.append(block);continue;
          }
          block.append(label((m.saved?'Saved · ':'Suggested · ')+m.from),node('h4',m.title),node('p',m.cue),hint(m.evidence));
          if(!m.saved){
            block.append(row(button('Save method',()=>send('save',m),'vp3-d-primary'),button('Dismiss',()=>send('dismiss',m))));
          }else if(m.targets.length){
            const list=node('div','','vp3-method-picks'),inputs=[];
            const approve=button('Approve trials',()=>{
              const chosen=inputs.filter(x=>x.checked).map(x=>x.value);
              const roles=m.targets.filter(o=>chosen.includes(o.kind)).map(o=>o.name);
              if(chosen.length&&chosen.length<=3&&window.confirm('Compare the original and adapted approaches for '+roles.join(', ')+'? Each test lasts up to 14 days. Nothing will be sent.'))send('start',m,{targets:chosen});
            },'vp3-d-primary');
            approve.disabled=true;
            block.append(node('h5','Choose up to three specialists'),hint('Each pair uses A and B once, in random order. Rate each reply in this library. '+(m.project?
              'Use “'+(m.context==='routine'?'Routine':'Unfamiliar')+' project.” after the specialist’s name to match this context.':
              'Applies to matching private Chat replies without an activity override.')));
            for(const o of m.targets){
              const pick=node('div'),check=node('input'),choice=node('label'),details=node('details');
              check.type='checkbox';check.value=o.kind;inputs.push(check);
              choice.append(check,node('strong',o.name));
              details.append(node('summary','Preview adaptation'),hint('Original · '+o.baseline),node('p',o.cue));
              pick.append(choice,hint(o.why),details);
              check.addEventListener('change',()=>{
                const n=inputs.filter(x=>x.checked).length;
                approve.disabled=!n;approve.textContent=n?'Approve '+n+(n===1?' trial':' trials'):'Approve trials';
                for(const input of inputs)input.disabled=!input.checked&&n>=3;
              });
              list.append(pick);
            }
            block.append(list,row(approve,remove));
          }else block.append(hint('No other eligible specialist is free for this method.'),row(remove));
          host.append(block);
        }
        const last=[];
        if(data.dismissed)last.push(button('Restore dismissed',()=>send('restore')));
        if(data.dismissed||saved||data.trials.length)last.push(button('Clear library',()=>{
          if(window.confirm('Clear all saved methods, comparisons and ratings in this library? Original approvals will be preserved.'))send('forget');
        }));
        if(last.length)host.append(row(...last));
        const matched=[...host.querySelectorAll('section')].find(n=>(focus?.kind&&n.dataset.role===focus.kind)||(focus?.id&&n.dataset.method===focus.id&&focus.decision==='save'));
        if(matched){matched.tabIndex=-1;matched.focus({preventScroll:true});matched.scrollIntoView({block:'nearest'});}
      }
      async function strategies(fields={decision:'review'},anchor=null){
        if(!visible()||request||!leave())return;
        dashboard?.dispose();dashboard=null;activity=null;clearTimeout(timer);
        const req=new AbortController(),limit=setTimeout(()=>req.abort(),20000);
        request=req;title.textContent='Strategy library';back.hidden=false;back.disabled=true;
        body.inert=true;status.textContent='Checking strategy evidence…';
        try{
          const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
            body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation:'strategies',...fields})});
          const data=await response.json(),s=data.state,b=s?.strategies;
          if(!visible()){modal.close();return;}
          if(!response.ok||data.ok!==true||s?.owner!==owner||s.agent!==agent||s.cid!==cid||s.scope!==scope||!b)throw Error('Unconfirmed');
          status.textContent='';
          if(fields.decision==='inspect'&&typeof b.answer==='string'){
            anchor.textContent=b.answer;anchor.hidden=false;return;
          }
          if(fields.decision==='draft'&&typeof b.prefix==='string'){
            const text=anchor.value.trim();
            if(text&&chat()?.stageSpecialistPrompt?.(b.prefix+text,cid)===true){
              modal.close();document.getElementById('chatInput')?.focus();
            }else{status.textContent='Finish your current Chat draft first. Your request is still here.';modal.scrollTop=0;}
            return;
          }
          if(!Array.isArray(b.methods)||!Array.isArray(b.trials)||!Number.isSafeInteger(b.revision))throw Error('Unconfirmed');
          modal.scrollTop=0;showStrategies(b,fields);
        }catch{
          if(!visible()){modal.close();return;}
          status.textContent='Could not verify this choice. Reload before trying again.';modal.scrollTop=0;
          if(!anchor)body.replaceChildren(row(button('Reload library',()=>void strategies()),button('Improvements',()=>void improvements())));
        }finally{clearTimeout(limit);request=null;back.disabled=false;body.inert=false;}
      }
      async function showPreferences(fields={decision:'review'},render=null){
        if(!visible()||request||!leave())return;
        dashboard?.dispose();dashboard=null;activity=null;clearTimeout(timer);
        const req=new AbortController(),limit=setTimeout(()=>req.abort(),20000);
        request=req;title.textContent='What my agent has learned';back.hidden=false;back.disabled=true;
        body.inert=true;status.textContent='Reviewing private preferences…';
        let message='Could not confirm this change. Reload to see what was saved.';
        try{
          const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
            body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation:'preferences',...fields})});
          const data=await response.json(),s=data.state,b=s?.preferences;
          if(response.status===403)message='Open your private Main Feed to review preferences.';
          if(response.status===409)message='Your evidence or choices changed. Reload to review them again.';
          if(!response.ok||!visible()||data.ok!==true||s?.owner!==owner||s.agent!==agent||s.cid!==cid||s.scope!==scope||
            !Number.isSafeInteger(b?.revision)||req.signal.aborted)throw Error('Unconfirmed');
          status.textContent='';
          if(render){render(b);return;}
          if(!Array.isArray(b.items)||!Array.isArray(b.history)||!b.token)throw Error('Unconfirmed');
          const moduleUrl=new URL('../agent-preferences-v1.js',url);
          moduleUrl.searchParams.set('v',s.preferences_version||'1');
          const {mountPreferences}=await import(moduleUrl.href);
          if(!visible()||req.signal.aborted)throw Error('Unconfirmed');
          mountPreferences({body,modal,node,button,row,hint,board:b,send:showPreferences,focus:fields.field,
            returnToReview:()=>void improvements()});
        }catch{
          if(!visible()){modal.close();return;}
          status.textContent=message;modal.scrollTop=0;
          body.replaceChildren(row(button('Reload preferences',()=>void showPreferences()),button('Improvements',()=>void improvements())));
        }finally{clearTimeout(limit);request=null;back.disabled=false;body.inert=false;}
      }

      async function plans(fields={decision:'review'},render=null){
        if(!visible()||request||!leave())return;
        dashboard?.dispose();dashboard=null;activity=null;clearTimeout(timer);
        const req=new AbortController(),limit=setTimeout(()=>req.abort(),20000);
        request=req;title.textContent='Project planner';back.hidden=false;back.disabled=true;
        body.inert=true;status.textContent='Checking project tasks…';
        let message='Could not verify the project. Reload to check its current state.';
        try{
          const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
            body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation:'plans',...fields})});
          const data=await response.json(),s=data.state,b=s?.plans;
          if(!visible()){modal.close();return;}
          if(response.status===403)message='Check access to Tasks & Lists and open the private Main Feed.';
          if(response.status===422)message='Check the dates, amounts and milestones. Use a future date within a year.';
          if(response.status===409)message='Check for a duplicate goal, changed task or unavailable specialist. Reload before continuing.';
          if(!response.ok||data.ok!==true||s?.owner!==owner||s.agent!==agent||s.cid!==cid||s.scope!==scope||!b)throw Error('Unconfirmed');
          status.textContent='';
          if(fields.decision==='draft'&&typeof b.draft==='string'){
            if(chat()?.stageSpecialistPrompt?.(b.draft,cid)===true){
              modal.close();document.getElementById('chatInput')?.focus();
            }else{status.textContent='Finish your current Chat draft first. Your project is still here.';modal.scrollTop=0;}
            return;
          }
          if(!Number.isSafeInteger(b.revision))throw Error('Unconfirmed');
          modal.scrollTop=0;
          if(render){render(b);return;}
          if(!Array.isArray(b.projects)||!Array.isArray(b.history))throw Error('Unconfirmed');
          const moduleUrl=new URL('../agent-project-planner-v1.js',url);
          moduleUrl.searchParams.set('v',s.planner_version||'1');
          const {mountPlanner}=await import(moduleUrl.href);
          if(!visible()||req.signal.aborted)throw Error('Unconfirmed');
          mountPlanner({body,modal,node,button,row,hint,board:b,send:plans,returnToReview:()=>void improvements(),
            openList:list=>handoff(()=>window.VP3AgentActivityHub?.openTaskList?.(list)===true)});
        }catch{
          if(!visible()){modal.close();return;}
          status.textContent=message;modal.scrollTop=0;
          if(!render||!body.querySelector('.vp3-plans'))body.replaceChildren(row(button('Reload planner',()=>void plans()),button('Improvements',()=>void improvements())));
        }finally{clearTimeout(limit);request=null;back.disabled=false;body.inert=false;}
      }

      function renderImprovements(board){
        const send=(decision,item,extra={})=>void improvements({decision,confirmed:true,revision:board.revision,
          ...(item?{id:item.id,token:item.token}:{}),...extra});
        const intro=node('section','','vp3-improve-head');
        const reload=button('Refresh',()=>void improvements());
        intro.append(node('h3','Private review'),hint('VP3 looks for repeated corrections, retries and project delays. You choose which changes to try.'));
        if(board.feed){
          const toggle=button('Main Feed reports '+(board.reports?'on':'off'),()=>send('reports',null,{enabled:!board.reports}));
          toggle.setAttribute('aria-pressed',String(board.reports));
          intro.append(row(button('What my agent has learned',()=>void showPreferences(),'vp3-d-primary'),button('Project planner',()=>void plans()),button('Strategy library',()=>void strategies()),toggle,reload),hint('When on, VP3 can post a private summary at most daily. Your report preference can limit this further.'));
        }else intro.append(row(reload),hint('Open Main Feed to manage reports and review phone projects.'));
        body.replaceChildren(intro);
        if(!board.items.length)intro.append(node('p','No recurring problems or active trials to review.'));
        const ratio=v=>v[1]?v[0]+' of '+v[1]:'No results yet';
        const outcomes=totals=>Object.entries(totals).filter(([,n])=>n).map(([key,n])=>n+' '+key).join(' · ')||'No starts yet';
        function comparison(card,item,r){
          const part=node('article','','vp3-decision');
          part.append(node('strong',r.label+' · '+(r.reverted?'Original restored':r.kept?'Approved':r.confidence+' confidence')),
            hint('A '+r.a.totals.completed+'/'+r.a.started+' complete · B '+r.b.totals.completed+'/'+r.b.started+' complete'),
            node('p',r.next));
          const details=node('details'),table=node('table'),head=node('tr');
          details.append(node('summary','Review evidence'));
          head.append(node('th','Measure'),node('th','A'),node('th','B'));table.append(head);
          for(const [name,read] of [
            ['Started',m=>m.started],['Clean finishes',m=>m.clean],['Corrections',m=>m.accuracy],
            ['Interruptions',m=>m.interruptions],['Minutes',m=>m.speed===null?null:Math.round(m.speed/6)/10]
          ]){
            const tr=node('tr');tr.append(node('th',name),...[r.a,r.b].map(m=>node('td',String(read(m)??'—'))));table.append(tr);
          }
          details.append(table,hint('A · '+outcomes(r.a.totals)),hint('B · '+outcomes(r.b.totals)),
            hint('Corrections, interruptions and time are averages per completion. A clean finish is on time without corrections, questions or blockers.'),
            hint(r.wins+' wins for B · '+r.losses+' for A · '+r.ties+' ties. '+(r.pairs?
              'Estimated range for B wins '+r.interval.join('–')+'% (95% Wilson interval).':'No settled pairs yet.')),
            hint('Approval needs at least six settled pairs, a lower bound above 50% and no loss in average performance, completions or clean finishes. Two consecutive setbacks with B restore the original.'));
          if(r.missing)details.append(hint(r.missing+' unavailable. These results cannot support adoption.'));
          if(r.monitor.started)details.append(hint('After approval · '+outcomes(r.monitor.totals)+' · '+r.monitor.clean+' clean.'));
          part.append(details);
          const actions=[];
          if(r.canAdopt)actions.push(button('Approve strategy',()=>{
            if(window.confirm('Use B on '+r.label.toLowerCase()+' projects with matching steps? You still review each new project.'))
              send('adopt',item,{context:r.context});
          },'vp3-d-primary'));
          if(r.arm)actions.push(button(r.kept?'Use approved strategy':r.a.started+r.b.started?'Continue testing':'Start '+r.label.toLowerCase()+' project',
            ()=>send('draft',item,{context:r.context})));
          if(actions.length)part.append(row(...actions));
          card.append(part);
        }
        function projectDecision(card,item){
          const d=item.decision;
          card.append(hint('Recent projects · '+outcomes(d.totals)),node('strong','Priority · '+d.label),hint(d.why));
          if(!item.canStop){
            const select=node('select');select.setAttribute('aria-label','Project priority');
            for(const [value,label] of [['auto','Suggest from history'],['accuracy','Accuracy'],['interruptions','Fewer interruptions'],
              ['speed','Speed'],['quality','First-pass quality']])select.add(new Option(label,value,false,value===(d.manual?d.goal:'auto')));
            card.append(row(select,button('Save priority',()=>send('goal',item,{goal:select.value}))));
          }
          if(d.contexts){
            card.append(hint('Choose the context before drafting. VP3 pairs A and B in random order. You choose recipients and review every message.'));
            for(const r of Object.values(d.contexts))comparison(card,item,r);
          }
        }
        for(const item of board.items){
          const project=item.type==='project',card=node('section','','vp3-improvement');
          const stages={learning:'Suggested',trial:'In trial',review:'Review results',recovery:'Restored',kept:'Kept'};
          card.append(node('small',(project?'Phone project · ':'')+(item.canKeep?'Ready to keep':stages[item.stage])),
            node('h3',item.title),node('p',item.reason));
          const actions=[];
          if(project&&item.decision)projectDecision(card,item);
          if(project&&item.results){
            const r=item.results;
            card.append(hint('Projects with setbacks · Before '+ratio(r.prior)+' · Trial '+ratio(r.recent)));
            if(r.recent[1]>=3&&r.difference!==null)card.append(hint('Average completion time '+(r.difference===0?'was unchanged.':
              'was '+Math.abs(r.difference)+' seconds '+(r.difference>0?'faster.':'slower.'))));
            if(r.streak===1)card.append(hint('One setback. A second in a row restores the previous workflow.'));
            actions.push(button('Use on new project',()=>send('draft',item),'vp3-d-primary'));
          }else if(!project){
            const p=directory.items.find(i=>i.id===item.kind);
            if(p)actions.push(button('Review replies',()=>openLearning(p,'',0,item.focus)));
            if(item.stage!=='learning')card.append(hint(item.metric+' · Before '+ratio(item.before)+' · Trial '+ratio(item.during)));
            if(item.stage==='trial')card.append(hint('Trial ends '+new Date(item.until*1000).toLocaleDateString()+'.'));
          }
          if(item.options.length){
            const details=node('details'),summary=node('summary','Compare '+item.options.length+(item.options.length===1?' option':' options'));
            details.append(summary,hint('Private replay uses past evidence. It cannot guarantee a better result.'));
            for(const [option,p] of item.options.entries()){
              const part=node('div','','vp3-improve-option');
              const coverage=!project?(p.matches?p.matches+' of '+p.total+' corrections asked for this.':'Untested · No matching corrections.'):
                p.kind==='collect'?p.matches+' of '+p.total+' projects matched. Covered all missing details in '+p.complete+'.':
                p.kind==='timing'?p.matches+' late responses would fit this deadline across '+p.total+' projects.':
                'Estimated overlap of '+p.seconds+' seconds across '+p.total+' projects.';
              const approve=button(project?'Approve for new projects':'Start 7-day trial',()=>{
                const notice=project?'Save this method for a new project? You still choose the phones and start each project.':
                  'Try this approach for up to seven days on new replies from '+item.title+'? You can stop at any time.';
                if(window.confirm(notice+'\n\n'+p.instruction))send('trial',item,{option});
              });
              part.append(node('strong',(project?'Step '+p.step+' · ':'')+p.label),node('p',p.instruction),hint(coverage),approve);
              if(project&&item.decision)part.append(button('Approve A/B test',()=>{
                if(window.confirm('Compare the original with this change on matching projects? Priority · '+item.decision.label+
                  '. You choose the context and start each project. No messages will be sent now.\n\n'+p.instruction))send('compare',item,{option});
              },'vp3-d-primary'));
              details.append(part);
            }
            card.append(details);
          }
          if(item.canKeep)actions.push(button('Keep improvement',()=>{
            if(window.confirm('Keep this approach for '+item.title+'?'))send('keep',item);
          },'vp3-d-primary'));
          if(item.canStop)actions.push(button(item.decision?.contexts?'Stop test and undo':item.stage==='kept'?'Undo strategy':item.stage==='recovery'?'End review':'Stop trial',()=>send('stop',item)));
          else if(item.stage!=='kept')actions.push(button('Dismiss',()=>send('dismiss',item)));
          if(actions.length)card.append(row(...actions));
          body.append(card);
        }
      }
      async function improvements(fields={decision:'review'}){
        if(!visible()||request||!leave())return;
        dashboard?.dispose();dashboard=null;activity=null;clearTimeout(timer);
        const req=new AbortController(),limit=setTimeout(()=>req.abort(),20000);
        request=req;title.textContent='Improvements';back.hidden=false;back.disabled=true;
        body.inert=true;status.textContent=fields.decision==='review'?'Checking past work…':'Checking your choice…';
        try{
          const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
            body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation:'improvements',...fields})});
          const data=await response.json(),s=data.state,b=s?.improvements;
          if(!visible()){modal.close();return;}
          if(!response.ok||data.ok!==true||s?.owner!==owner||s.agent!==agent||s.cid!==cid||s.scope!==scope||!b)
            throw Error('Unconfirmed');
          status.textContent='';modal.scrollTop=0;
          if(fields.decision==='draft'){
            if(window.VP3PhoneDelegationV1?.projectTrial?.({owner,agent,cid},b.draft)===true)modal.close();
            else status.textContent='Open Phone tasks in Main Feed to start a new project.';
            return;
          }
          if(!Array.isArray(b.items)||!Number.isSafeInteger(b.revision)||typeof b.reports!=='boolean')throw Error('Unconfirmed');
          renderImprovements(b);
        }catch{
          if(!visible())return;
          status.textContent='This review could not be verified. Reload to check the latest evidence and saved choices.';
          body.replaceChildren(row(button('Reload improvements',()=>void improvements())));modal.scrollTop=0;
        }finally{
          clearTimeout(limit);request=null;back.disabled=false;body.inert=false;
        }
      }
      function renderOverview(items,initial){
        if(!Array.isArray(items)||!directory||items.some(r=>!directory.items.some(i=>i.id===r.kind)))throw Error('Access changed');
        updateReviews(items.filter(r=>r.monitor?.attention).map(r=>({kind:r.kind,message_id:reviews.find(n=>n.kind===r.kind)?.message_id||0})));
        const root=node('section','','vp3-outcome-overview'),list=node('div'),top=node('div','','vp3-learn-tag');
        top.append(node('span','Private to this agent'),button('Refresh',()=>void load(null,'',true)));
        const stats=node('div','','vp3-outcome-stats');
        const hasPhase=(r,key)=>r.phase===key||Object.values(r.activities||{}).some(a=>a.phase===key);
        for(const [label,test] of [['In trial',r=>hasPhase(r,'trial')],['To review',r=>hasPhase(r,'review')||r.monitor?.attention],['Shared',r=>r.shared]]){
          const box=node('div');box.append(node('strong',String(items.filter(test).length)),node('small',label));stats.append(box);
        }
        const filter=node('select');filter.setAttribute('aria-label','Filter learning dashboard');
        for(const [key,label] of [['all','All specialists'],['decline','Results slipped'],['monitor','Kept approaches'],['trial','In trial'],['review','To review'],['shared','Shared approaches'],['tracked','Linked tasks'],['paused','Paused']]){
          filter.append(new Option(label,key));
        }
        if(initial==='decline')filter.value='decline';
        const priority={review:0,trial:1,preview:2,learning:3,paused:4};
        const rank=r=>r.monitor?.attention?-1:Math.min(priority[r.phase],...Object.values(r.activities||{}).map(a=>priority[a.phase]));
        const phases={review:'Review now',trial:'Trial',preview:'Preview',learning:'Learning',paused:'Paused'};
        function draw(){
          list.replaceChildren();
          const rows=items.filter(r=>filter.value==='all'||hasPhase(r,filter.value)||
            filter.value==='monitor'&&r.monitor||filter.value==='decline'&&r.monitor?.level==='decline'||
            filter.value==='review'&&r.monitor?.attention||
            filter.value==='shared'&&r.shared||filter.value==='tracked'&&r.tracked);
          rows.sort((a,b)=>rank(a)-rank(b)||(b.when||0)-(a.when||0));
          for(const r of rows){
            const item=directory.items.find(i=>i.id===r.kind);
            const entry=button('',()=>{returnToOverview=true;openLearning(item);},'vp3-outcome-entry');
            const line=node('div'),tag=node('span',phases[r.phase]);
            line.append(node('strong',item.name),tag);entry.append(line);
            entry.dataset.phase=r.phase;entry.setAttribute('aria-label','Review learning for '+item.name);
            entry.append(node('small',[r.style,r.shared?'Shared':'',r.tracked?r.tracked+' linked':'',
              r.phase==='trial'?'Ends '+new Date(r.until*1000).toLocaleDateString():''].filter(Boolean).join(' · ')));
            if(r.monitor){
              const m=r.monitor;
              if(m.attention){tag.textContent='Review results';entry.dataset.phase='review';}
              const label=m.level==='decline'?(m.attention?'Results slipped':'Watching quietly'):
                m.level==='collecting'?'Collecting results':m.level==='watching'?'Watching':'Holding steady';
              const note=node('small',label+' · '+m.label+' · '+m.benchmark.join('/')+' kept → '+
                (m.recent[1]?m.recent.join('/')+' recent':'no new results'));
              if(m.attention)note.className='vp3-monitor-warning';
              entry.append(note);
            }
            for(const a of Object.values(r.activities||{})){
              if(a.override||a.phase!=='learning')entry.append(node('small',a.label+' · '+(a.phase==='learning'?'Saved':phases[a.phase])));
            }
            if(r.decision){
              const m=r.saved_measure;
              entry.append(node('small','Last decision · '+r.decision+' · '+new Date(r.when*1000).toLocaleDateString()+
                (m?' · '+m.before.join('/')+' → '+m.during.join('/')+' completed':'')));
            }
            list.append(entry);
          }
          if(!rows.length)list.append(hint('No specialists match this filter.'));
        }
        filter.addEventListener('change',draw);draw();
        root.append(top,stats,hint('Select a specialist to check current task results, review a change or stop sharing.'),filter,list);
        title.textContent='Learning dashboard';chosen='';back.hidden=false;body.replaceChildren(root);
      }
      function openLearning(item,seed='',targetReply=0,focus=''){
        if(!visible()||request||!leave())return;
        dashboard?.dispose();activity=null;clearTimeout(timer);chosen=item.id;
        const root=node('div','','vp3-learn'),feedback=node('div','','vp3-learn-feedback');
        const question=node('textarea'),compose=node('section'),resume=node('p','','vp3-d-hint');
        question.rows=3;question.maxLength=5000;question.placeholder='What would you like to work on?';
        question.value=seed;question.setAttribute('aria-label','Question for '+item.name);
        const draft=button('Draft in Chat',()=>void update('check'),'vp3-d-primary');
        const composeTitle=node('h3','Ask in private Chat');
        compose.append(composeTitle,resume,question,row(draft));
        let workflowOpen=false,workflowReply=0;
        let currentReview=null,waiting=false,changed=false,expiry=0,tracking=0;
        const active=()=>visible()&&root.isConnected&&chosen===item.id;
        dashboard={leave:()=>!waiting&&(!changed||window.confirm('Discard this unsent question?')),
          dispose:()=>clearTimeout(expiry)};
        question.addEventListener('input',()=>{changed=!!question.value.trim();});
        back.hidden=false;title.textContent=item.name+' · Learning';body.replaceChildren(root);
        modal.scrollTop=0;status.textContent='';void update('open');
        function feedbackLink(r){
          const a=node('a','Reply #'+r.reply);
          const target=new URL('chat.php',location.href);
          target.searchParams.set('agent',agent||'system');target.searchParams.set('conversation_id',cid);
          target.searchParams.set('message_id',r.reply);
          a.href=target.href;a.target='_blank';a.rel='noopener';
          return a;
        }
        function workflowPanel(v){
          const panel=node('details','','vp3-flow');
          const updateFlow=(decision,data={})=>void update('workflow',{token:v.token,decision,...data});
          const act=(title,decision,primary=false)=>button(title,()=>updateFlow(decision),primary?'vp3-d-primary':'');
          const descriptions={
            ambiguous:'Several recordings could match. Add the artist or version.',
            missing:'No eligible recording matched. Check the title and availability.',
            spelling:'A different spelling matched a single recording.',
            ranking:'The useful citation appeared below the first result.',
            unfinished:'The task was left unfinished.',wrong:'The selected result was wrong.',retry:'Another attempt was needed.'
          };
          const summary=node('summary','Workflow learning');
          summary.append(node('span',v.regressed?'Restoring':v.winner?'Review change':v.previous?'Monitoring':v.cases.length+' recent'));
          panel.append(summary);panel.open=workflowOpen;
          panel.addEventListener('toggle',()=>{if(panel.isConnected)workflowOpen=panel.open;});
          const body=node('div','','vp3-flow-body');
          panel.append(body);
          body.append(node('strong',v.plans[v.regressed?v.previous:v.active]),
            hint(v.music?'For single VP3 song requests. Exact matches take priority. Ambiguous results still need your choice.':
              'For private Cloud Knowledge searches with multiple results. Choose the most useful citation from each reply.'));
          if(v.regressed||v.reason==='regression')body.append(node('p','Two problems in a row. The previous strategy is back in use.','vp3-flow-note'));
          else if(v.previous)body.append(hint('Monitoring '+v.observations+' results since approval. Two consecutive problems restore the previous strategy.'));
          if(v.regressed){
            body.append(row(act('Save automatic rollback','recover')));
            return panel;
          }
          if(v.previous)body.append(row(act('Undo strategy','undo')));
          if(v.blocked)body.append(hint('Set aside · '+v.plans[v.blocked]),row(act('Reconsider strategy','reconsider')));
          if(!v.cases.length){
            body.append(hint('No eligible lookups yet. Select the matching type of work above to review its results.'));
            return panel;
          }
          const repeated=Object.entries(v.causes).filter(([,n])=>n>=2);
          if(repeated.length){
            body.append(node('strong','Recurring problems'));
            for(const [reason,n] of repeated)body.append(hint(n+' times · '+descriptions[reason]));
          }
          body.append(node('strong','Private replay'),hint('Same '+v.samples+' comparable lookups. No new searches, playback or token charges.'));
          const grid=node('div','','vp3-flow-grid');
          for(const [id,label] of Object.entries(v.plans)){
            const m=v.stats[id],tile=node('div');
            const score=v.samples?m.hits+' / '+v.samples+' · '+Math.round(m.hits*100/v.samples)+'%':'Awaiting evidence';
            tile.append(node('small',id===v.active?'Current':id===v.winner?'Proposed':'Alternative'),
              node('span',label),node('strong',score));
            if(id===v.winner)tile.classList.add('vp3-flow-best');
            if(m.lost)tile.append(node('small',m.lost+' earlier matches lost'));
            grid.append(tile);
          }
          body.append(grid,hint(v.music?'Replay counts confirmed matches and unique title recoveries. Only a verified start or your confirmation counts as completed.':
            'Accuracy measures how often your chosen citation would be first. Replay cannot predict task completion.'));
          if(v.winner)body.append(node('strong','Proposed · '+v.plans[v.winner]),
            hint('Matched '+(v.stats[v.winner].hits-v.stats[v.active].hits)+' more lookups without losing earlier matches.'),
            row(act('Approve strategy','approve',true),act('Set aside','decline')));
          else if(!v.regressed)body.append(hint('A proposal needs at least three comparable cases, a repeated problem and two more matches without losing a prior match.'));
          body.append(node('strong','Observed performance'));
          for(const [id,m] of Object.entries(v.stats)){
            if(!m.tries)continue;
            const line=node('div','','vp3-flow-line');
            line.append(node('strong',v.plans[id]+' · '+m.tries+' attempts'),
              hint((m.known?m.completed+' of '+m.known+' completed':'Completion unknown')+' · '+m.retries+' reported retries'),
              hint((m.ms===null?'Time unreported':m.ms+' ms average ('+m.time_samples+' timed)')+' · '+
                (m.cost===null?'Cost unreported':m.cost+' Cloud tokens ('+m.cost_samples+' metered)')));
            body.append(line);
          }
          body.append(node('strong','Review recent results'));
          for(const r of v.cases){
            const line=node('div','','vp3-flow-line'),select=node('select');
            select.setAttribute('aria-label','Outcome for reply '+r.reply);
            select.append(new Option(r.confirmed?'Verified playback':'No rating',''));
            if(r.found)select.append(new Option('Correct and completed','done'));
            for(let i=1;i<=r.slots;i++)select.append(new Option('K'+i+' was most useful','k'+i));
            for(const [id,label] of [['wrong','Wrong result'],['retry','Needed a retry'],['unfinished','Unfinished']])select.append(new Option(label,id));
            select.value=r.choice;
            select.addEventListener('change',()=>{workflowReply=r.reply;updateFlow('rate',{reply:r.reply,choice:select.value});});
            line.append(feedbackLink(r),hint(v.plans[r.plan]));
            if(r.cause)line.append(hint(descriptions[r.cause]));
            line.append(select);body.append(line);
          }
          return panel;
        }
        function render(l){
          const style=id=>l.styles[id].label,cue=id=>l.styles[id].cue;
          const trial=l.phase==='trial',review=l.phase==='review',preview=l.phase==='preview';
          const during=trial||review,paused=l.phase==='paused';
          const results=l.outcomes;
          const specialistName=kind=>directory.items.find(i=>i.id===kind)?.name||'Another specialist';
          const act=(title,op,data={},primary=false)=>button(title,()=>void update(op,data),primary?'vp3-d-primary':'');
          const head=node('section','','vp3-learn-head');
          const tag=node('div','','vp3-learn-tag');
          tag.append(node('span',({learning:'Current approach',preview:'Preview',trial:'Seven-day trial',review:'Ready for review',paused:'Learning paused'})[l.phase]));
          tag.append(act('Refresh','open'));head.append(tag);
          root.replaceChildren(head);
          if(l.rebound){
            head.append(node('h3','Access changed'),hint('Earlier feedback is no longer in use. Clear the old learning record to start again.'),row(act('Clear old learning','forget')));
            return;
          }
          if(Object.keys(l.activities||{}).length){
            const scopeLabel=node('label','','vp3-learn-focus'),picker=node('select');
            picker.setAttribute('aria-label','Type of work');
            picker.append(new Option('Specialist default',''));
            for(const [key,a] of Object.entries(l.activities)){
              const state=({trial:'Trial',review:'Review',preview:'Preview',paused:'Paused'})[a.phase];
              picker.append(new Option(a.label+(state?' · '+state:a.override?' · Saved':''),key));
            }
            picker.value=focus;
            picker.addEventListener('change',()=>void update('open',{focus:picker.value}));
            scopeLabel.append(node('strong','Type of work'),picker);
            head.append(scopeLabel);
            if(focus)head.append(hint('Only for '+l.activities[focus].label.toLowerCase()+'. Other requests use their own settings or the specialist default.'));
          }
          if(l.workflow)head.append(workflowPanel(l.workflow));
          const recovery=({ratings:'Two consecutive ratings were negative.',corrections:'You corrected two replies in a row.',
            failures:'Two attempts at the same operation failed in a row.',decline:'Comparable work finished less often than before.'})[l.recovered];
          if(recovery){
            const box=node('div','','vp3-learn-stopped');
            box.append(node('strong','Trial stopped automatically'),hint(recovery+' VP3 restored '+style(l.current)+'. You can review another approach below.'));
            head.append(box);
          }
          head.append(node('h3',style(l.recovered?l.current:l.candidate||l.current)));
          if(!paused){
            const note=node('section','','vp3-everyday-note');
            if(l.feedback&&(!l.idea||l.idea.style!==l.feedback.change||l.feedback.focus!==focus)){
              const f=l.feedback,ref={feedback:f.reply};
              const scoped=f.focus&&f.focus!==focus;
              const previewChange=scoped?act('Review '+l.activities[f.focus].label,'open',{focus:f.focus},true):
                act('Preview my change','accept_feedback',ref,true);
              note.append(node('strong','You asked for a change'),hint(style(f.change)+' · '+cue(f.change)),
                hint(scoped?'This request applies to one type of work.':'This came from your correction in private Chat. Preview it before starting a trial.'),feedbackLink(f),
                row(previewChange,act('Skip this change','skip_feedback',ref)));
              if(l.avoid?.[f.change])note.append(hint('You previously stopped this approach. This would be a new trial.'));
            }else{
              const detail=node('details');
              detail.append(node('summary','How everyday Chat learns'),
                hint('A saved tool result, a named specialist or one clear topic can link a reply. Unclear requests and background posts are left out.'),
                hint('Say “Keep it short” after a reply, or name the specialist, such as “Planning, show me the evidence.” A change needs your approval.'),
                hint('Private ratings and work results stay separate. Confirmed VP3 playback starts count only with listening access. A request alone never counts as playback.'));
              note.append(detail);
            }
            if(l.avoid&&Object.keys(l.avoid).length){
              const prior=node('details');prior.append(node('summary','Approaches VP3 will avoid suggesting'));
              for(const [id,why] of Object.entries(l.avoid))prior.append(hint(style(id)+' · '+(why==='undo'?'You undid this change.':'The earlier trial did not improve results.')));
              prior.append(hint('You can still request a fresh trial. Forget learning clears this history.'));
              note.append(prior);
            }
            head.append(note);
            if(!preview&&l.signals){
              const panel=node('div','','vp3-learn-signals');
              for(const [key,label] of [['corrections','Corrections'],['retries','Retries'],['completed','Completed'],['unused','Unused']]){
                const box=node('div');box.append(node('strong',String(l.signals[key])),node('small',label));panel.append(box);
              }
              const why=node('details');
              why.append(node('summary','What these counts mean'),hint('A correction counts once per reply. Retrying the same request after failure or clarification counts as a retry. Only you can mark a suggestion unused. Completed actions include the results shown below.'));
              head.append(panel,why);
            }
            if(l.idea){
              const idea=l.idea,card=node('div','','vp3-learn-suggestion');
              const edit=node('select'),text=node('p',idea.cue);
              edit.setAttribute('aria-label','Edit improvement');
              for(const [key,s] of Object.entries(l.styles)){
                if(key!==l.current&&key!==l.candidate&&!l.avoid?.[key])edit.append(new Option(s.label,key));
              }
              edit.value=idea.style;
              edit.addEventListener('change',()=>{text.textContent=cue(edit.value);});
              const tryIt=button('Preview suggestion',()=>void update('preview_idea',{token:idea.token,style:edit.value}),'vp3-d-primary');
              card.append(node('strong',recovery?'Try a different approach':'Suggested improvement'),hint(idea.why),edit,text,
                row(tryIt,act('Dismiss suggestion','skip_idea',{token:idea.token})));
              head.append(card);
            }
          }
          const m=results.monitor,repair=results.repair;
          if(m&&l.phase==='learning'){
            const card=node('section','','vp3-monitor');
            const slipping=m.level==='decline';
            card.dataset.level=m.level;
            const heading={collecting:'Checking your saved approach',steady:'Holding steady',watching:'Watching recent results',
              decline:m.attention?'Results slipped':'Watching quietly'}[m.level];
            card.append(node('strong',heading),hint('Compared with the trial you kept on '+new Date(m.at*1000).toLocaleDateString()+'.'));
            for(const g of m.metrics){
              const group=node('div','','vp3-monitor-group');
              group.append(node('strong',g.label));
              for(const [label,score] of [['Kept',g.benchmark],['Recent',g.recent]]){
                const line=node('div'),bar=node('progress');bar.max=score[1]||1;bar.value=score[0];
                bar.setAttribute('aria-label',label+' '+g.label);
                line.append(node('small',label),bar,node('small',score[1]?score.join('/'):'—'));group.append(line);
              }
              if(g.delta!==null)group.append(node('small',g.delta===0?'No change':Math.abs(g.delta)+' percentage points '+(g.delta>0?'higher':'lower')));
              else group.append(node('small',(3-g.recent[1])+' more '+(g.recent[1]===2?'result':'results')+' needed for comparison'));
              card.append(group);
            }
            if(slipping){
              card.append(hint(results.shared?'Your saved approach is still active. Sharing is on hold until results improve.':
                'Your saved approach stays active until you approve a trial.'),
                ...(m.suggested?[node('strong','Suggested correction · '+style(m.suggested)),node('p',cue(m.suggested),'vp3-learn-cue')]:
                  [hint('Earlier trials covered the available approaches. Choose a change below to retry one yourself.')]),
                row(...(m.suggested?[act('Preview correction','correct',{token:m.token},true)]:[]),
                  act(m.attention?'Keep watching':'Show review again',m.attention?'acknowledge':'revisit',{token:m.token})),
                hint('Keep watching clears the alert until these results change.'));
            }
            const how=node('details');how.append(node('summary','When VP3 flags a change'),
              hint('VP3 checks up to five recent results of the same kind. A review needs at least three results, two misses and a drop of 20 percentage points or more. A new trial needs your approval.'));
            card.append(how);head.append(card);
          }
          if(repair){
            const card=node('section','','vp3-monitor');
            card.dataset.level=!repair.valid?'decline':repair.reached?'steady':'watching';
            card.append(node('strong','Recovery goal · '+repair.label),
              hint('Match the saved '+repair.target.join('/')+' rate over at least three new results. '+(repair.during[1]?'Trial so far · '+repair.during.join('/')+'.':'')));
            if(!repair.valid)card.append(hint('The original results changed. Close this proposal or stop the trial and review the latest evidence.'));
            else if(repair.reached)card.append(hint('Recovery goal reached. Other review checks still apply.'));
            head.append(card);
          }
          if(paused){
            head.append(hint('Your saved approach is on hold. New guided trials and ratings are paused.'),row(act('Resume learning','resume',{},true)));
          }else if(preview){
            if(results.from)head.append(hint('Adapted from '+specialistName(results.from)+'. This trial uses your own results.'));
            head.append(hint('Current approach · '+style(l.current)),node('p',cue(l.candidate),'vp3-learn-cue'),
              hint((focus?'This trial applies only to matching private Chat requests. ':'This trial applies to everyday Chat, guided requests and private planning. ')+
                'VP3 checks results and ratings separately. A repeated problem can stop the trial early. Only you can make a change permanent.'));
            const approval=row();
            if(!repair||repair.valid)approval.append(act('Start 7-day trial','start',{},true));
            approval.append(act('Dismiss','dismiss'));head.append(approval);
          }else{
            if(l.recovered)head.append(hint('Ended trial · '+style(l.candidate)));
            else if(l.candidate||l.current!=='standard')head.append(node('p',cue(l.candidate||l.current),'vp3-learn-cue'));
            if(trial)head.append(hint('Active until '+new Date(l.until*1000).toLocaleString()+'. You can stop at any time.'));
            if(review&&!recovery)head.append(hint('Trial ended. '+style(l.current)+' is back in use until you decide.'));
            const scores=node('div','','vp3-learn-scores');
            const metric=(name,[hits,total])=>{
              const stat=node('div');stat.append(node('small',name),node('strong',hits+' of '+total+' helpful'));
              const meter=node('progress');meter.max=total||1;meter.value=hits;meter.setAttribute('aria-label',name+' helpful replies');
              stat.append(meter);scores.append(stat);
            };
            metric(during?'Before':'Last five ratings',l.comparison.before);
            if(during)metric('Trial',l.comparison.during);
            head.append(scores);
            const outcomes=node('div','','vp3-outcome-panel');
            outcomes.append(node('h3','Work results'),hint(results.assessment));
            for(const g of results.groups){
              const line=node('div','','vp3-outcome-metric');
              line.append(node('strong',g.label),node('span',(during?'Before '+g.before.join('/')+' · Trial '+g.during.join('/'):g.before.join('/'))+' completed'));
              if(g.delta!==null)line.append(node('small',(g.delta>0?'+':'')+g.delta+' percentage points'));
              outcomes.append(line);
            }
            for(const linked of results.tracked){
              const detail=node('div','','vp3-outcome-linked');
              const unlink=act('Stop tracking','untrack',{reply:linked.reply});
              detail.append(node('strong',linked.title||'Task unavailable'),node('small',linked.state+' · Reply #'+linked.reply),unlink);
              outcomes.append(detail);
            }
            const info=node('details');
            info.append(node('summary','How results are measured'),
              hint('Results come from verified actions on eligible Chat replies. Tasks count when completed or cancelled. A cancellation counts as closed without completion. Open tasks, reads, drafts and queued work stay out of the rate.'),
              hint('VP3 checks the last five decided results per action in the recent Chat history and the tasks linked here. Refresh to check again.'));
            for(const record of results.rows){
              const line=node('div','','vp3-learn-line');
              line.append(feedbackLink(record),node('small',record.label+' · '+record.state));info.append(line);
            }
            if(results.duplicates)info.append(hint('Duplicate records excluded · '+results.duplicates));
            outcomes.append(info);head.append(outcomes);
            if(during){
              const d=l.comparison.delta;
              if(d!==null)head.append(hint(d===0?'The helpful rates were equal.':
                'Helpful replies went '+(d>0?'up ':'down ')+Math.abs(d)+' percentage points.'));
              const actions=row();
              if(l.comparison.can_keep)actions.append(act('Keep this approach','keep',{},true));
              else if(repair&&!repair.reached)head.append(hint('Keep becomes available only after the recovery goal and the regular trial checks pass.'));
              else if(!recovery)head.append(hint('Keep needs at least three trial ratings or three comparable results per period. VP3 looks for a majority of successes, improvement where comparisons are available and no declines.'));
              actions.append(act(trial?'Stop trial':recovery?'Finish review':'Restore original','restore'));head.append(actions);
            }
            if(l.recommendation&&during&&!l.recovered){
              const r=l.recommendation,card=node('div','','vp3-learn-suggestion');
              card.append(node('strong','Suggested change · '+style(r.style)),hint(r.reason?'Based on work results':'You requested this change on '+r.count+' separate replies.'),
                node('p',cue(r.style)),act('Preview suggestion',during?'revise':'preview',{style:r.style},true));
              head.append(card);
            }
            const choose=node('details');choose.append(node('summary',during?'Try another approach':'Choose a change to try'));
            if(during)choose.append(hint('Choosing a revision ends this trial. The new approach needs your approval.'));
            for(const [key,s] of Object.entries(l.styles)){
              if(key===l.current||key===l.candidate)continue;
              const b=act(s.label,during?'revise':'preview',{style:key});
              b.classList.add('vp3-learn-choice');b.setAttribute('aria-label','Preview '+s.label);
              b.append(node('small',s.cue));choose.append(b);
            }
            head.append(choose);
            if(!during&&!focus){
              const share=node('div','','vp3-outcome-share');
              if(results.shared||results.can_share){
                share.append(hint(results.shared&&m?.level==='decline'?'New trials from this offer are blocked until results recover. You can also stop sharing.':
                  'Offer only the approved response style to your other specialists. Each needs a separate trial.'),
                  act(results.shared?'Stop sharing':'Share this approach','share',{shared:!results.shared}));
              }
              if(!results.offers)share.append(act('See shared approaches','offers'));
              else if(!results.offers.length)share.append(hint('No new approaches shared yet. A specialist can share an approved improvement after a measured trial.'));
              else for(const offer of results.offers){
                const from=specialistName(offer.kind);
                share.append(node('strong',from+' · '+style(offer.style)),hint(cue(offer.style)),
                  act('Preview from '+from,'borrow',{donor:offer.kind,token:offer.token}));
              }
              head.append(share);
            }
            feedback.replaceChildren();
            const section=node('section');section.append(node('h3','Rate replies'),
              hint('Choose Helpful or the change you wanted. Changing a rating replaces it. Open a reply to review it in Chat.'));
            const choices={helpful:'Helpful',short:'Too long',next:'Need a next step',proof:'Need evidence',example:'Need an example',detail:'Need more detail',unused:'Didn’t use this'};
            for(const r of l.replies){
              const card=node('article'),label=node('div','','vp3-learn-line');
              label.append(feedbackLink(r),node('small',new Date(r.at).toLocaleString()));
              if(r.source){
                const why={player:'Confirmed playback',receipt:'Verified tool result',request:'One clear topic in your request',named:'You named this specialist'};
                card.append(node('strong',item.name+' · '+(why[r.source]||'Everyday Chat')),
                  hint(r.source==='receipt'?'VP3 kept the original tool result. Your rating is separate.':
                    'Reply approach · '+style(l.candidate&&during?l.candidate:l.current)));
              }
              const select=node('select');select.dataset.reply=r.reply;select.setAttribute('aria-label','Rating for reply '+r.reply);
              select.append(new Option('Choose a rating',''));
              for(const [key,name] of Object.entries(choices))select.append(new Option(name,key));
              select.value=r.choice||'';
              const ref={reply:r.reply,hash:r.hash};
              const save=button('Save rating',()=>void update('rate',{...ref,choice:select.value}),'vp3-d-primary');
              select.addEventListener('change',()=>{save.disabled=!select.value||select.value===r.choice;});
              save.disabled=true;
              card.append(label,row(select,save));
              if(!review&&r.trackable&&results.tracked.length<5){
                if(tracking===r.reply&&results.options){
                  const pick=node('select');pick.setAttribute('aria-label','Open task for reply '+r.reply);
                  pick.append(new Option('Choose an open task',''));
                  for(const t of results.options)pick.append(new Option(t.title,String(t.id)));
                  const link=button('Link task',()=>{
                    const task=results.options.find(t=>t.id===Number(pick.value));
                    if(task)void update('track',{...ref,task:task.id,key:task.key});
                  },'vp3-d-primary');
                  link.disabled=true;pick.addEventListener('change',()=>{link.disabled=!pick.value;});
                  if(results.options.length)card.append(hint('Only the task status is tracked. Your task stays in Tasks & Lists.'),row(pick,link));
                  else card.append(hint('No available open tasks in this private Chat.'));
                  card.dataset.picker='active';
                }else card.append(button('Track a task',()=>{tracking=r.reply;void update('tasks');}));
              }
              if(r.choice)card.append(act('Remove rating','remove',ref));
              section.append(card);
            }
            if(l.replies.length){feedback.append(section);root.append(feedback);}
            if(!review&&!focus){
              resume.textContent='You can also use ordinary Chat. This guided draft explicitly selects the specialist and approach.';
              const note=node('p',l.prefix.trim(),'vp3-learn-cue');compose.querySelector('.vp3-learn-cue')?.remove();question.before(note);
              root.append(compose);
            }
          }
          const controls=node('section','','vp3-learn-privacy');
          if(l.history.length){
            const details=node('details');details.append(node('summary','Review history ('+l.history.length+')'));
            for(const h of l.history){
              const entry=node('div','','vp3-learn-event');
              entry.append(node('strong',style(h.to)+' · '+h.decision),
                hint(new Date(h.at*1000).toLocaleDateString()+' · Before '+h.before.join('/')+' helpful · Trial '+h.during.join('/')+' helpful'));
              if(h.measure)entry.append(hint('Completed · '+h.measure.before.join('/')+' before · '+h.measure.during.join('/')+' during trial'));
              details.append(entry);
            }
            controls.append(details);
          }
          const actions=row();
          if(m&&l.phase==='learning'&&(m.can_notify||m.notify)){
            controls.append(node('h3','Private review alerts'),
              hint('Optional Main Feed notice for this specialist. At most once a day when results slip. No task titles or message text.'),
              row(act(m.notify?'Stop Main Feed alerts':'Notify me in Main Feed','notify',{enabled:!m.notify})));
          }
          if(l.undo&&l.phase==='learning')actions.append(act('Undo last change','undo'));
          if(!paused)actions.append(act('Pause learning','pause'));
          const forget=button('Forget learning',()=>{
            if(window.confirm(focus?'Clear learning for this type of work and return to the specialist default?':'Clear this specialist’s ratings, trials and learned preferences for this agent? Your Chat messages and saved prompts stay in place.'))void update('forget');
          });
          actions.append(forget);
          controls.append(hint('Private to this agent and specialist. Learning uses ratings, result counts and references to saved replies. Only approved private alerts can be posted.'),actions);
          root.append(controls);
        }
        async function update(operation,extra={}){
          if(!active()||request||waiting)return;
          const q=question.value.trim(),check=operation==='check';
          if(check&&!q){question.focus();status.textContent='Enter a question first.';return;}
          const old=currentReview;
          const req=new AbortController(),limit=setTimeout(()=>req.abort(),15000);
          request=req;waiting=true;root.inert=true;back.disabled=true;status.textContent=operation==='open'?'Loading…':check?'Checking…':'Saving…';
          try{
            const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:req.signal,
              headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
              body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_learning',operation,kind:item.id,focus,
                ...(operation==='open'?{}:{stamp:old.stamp,learning_revision:old.revision,phase:old.phase}),
                ...(['preview','revise','start','keep','track','preview_idea'].includes(operation)?{outcome_revision:old.outcomes.revision}:{}),...extra})});
            if(!active())return;
            if([401,403].includes(response.status)){modal.close();return;}
            const data=await response.json(),s=data.state,l=s?.learning;
            if(!active())return;
            if(!response.ok||!data.ok)throw Error('refresh');
            if(s.owner!==owner||s.agent!==agent||s.cid!==current()||s.scope!==scope||l?.kind!==item.id||(l.focus||'')!==(extra.focus??focus)||
              !Number.isSafeInteger(l.revision)||!l.stamp||!l.styles?.[l.effective]||!Array.isArray(l.replies)||!l.outcomes?.revision||
              typeof l.prefix!=='string'||(operation!=='open'&&(old.stamp!==l.stamp||l.revision<old.revision))){modal.close();return;}
            if(check){
              if(l.prefix!==old.prefix||l.rebound||l.revision!==old.revision)throw Error('refresh');
              if(chat()?.stageSpecialistPrompt?.(l.prefix+q,cid)===true){
                pending={kind:item.id,cid,scope,stamp:l.stamp,prefix:l.prefix,floor:l.floor,expires:Date.now()+900000,seen:new Set()};
                changed=false;modal.close();document.getElementById('chatInput')?.focus();return;
              }
              status.textContent='Chat is busy or has a draft. Your question is still here.';modal.scrollTop=0;return;
            }
            currentReview=l;focus=l.focus||'';if(!focus)reviewChanged(l.kind,l.outcomes,l.phase);render(l);
            if(!['open','tasks','offers','check'].includes(operation)){updateEveryday([]);void everyday();}modal.scrollTop=0;clearTimeout(expiry);
            if(operation==='tasks'||operation==='offers'){
              const destination=root.querySelector(operation==='tasks'?'[data-picker="active"]':'.vp3-outcome-share');
              if(destination)requestAnimationFrame(()=>{if(active())destination.scrollIntoView({block:'center'});});
            }else tracking=0;
            if(operation==='workflow'&&workflowReply){
              const pick=root.querySelector('[aria-label="Outcome for reply '+workflowReply+'"]');
              workflowReply=0;
              if(pick)requestAnimationFrame(()=>{if(active()){pick.focus({preventScroll:true});pick.scrollIntoView({block:'center'});}});
            }
            if(targetReply){
              const select=root.querySelector('select[data-reply="'+targetReply+'"]');
              targetReply=0;
              if(select)requestAnimationFrame(()=>{if(active()){select.focus({preventScroll:true});select.scrollIntoView({block:'center'});}});
            }
            if(l.phase==='trial')expiry=setTimeout(()=>{if(active())void update('open');},Math.max(3000,l.remaining*1000+1000));
            status.textContent=({workflow:'Workflow updated.',rate:'Rating saved.',remove:'Rating removed.',start:'Trial started.',keep:'Change saved.',restore:'Original approach restored.',
              notify:l.outcomes.monitor?.notify?'Main Feed alerts on.':'Main Feed alerts off.',
              skip_idea:'Suggestion dismissed.',preview_idea:'Preview ready.',
              accept_feedback:'Preview ready. Your current approach is unchanged.',skip_feedback:'Change skipped.',
              acknowledge:'Watching for new results.',revisit:'Review restored.',
              track:'Task linked.',untrack:'Tracking stopped.',share:l.outcomes.shared?'Approach shared.':'Sharing stopped.',
              undo:'Last change undone.',forget:'Learning cleared.',resume:'Learning resumed.',pause:'Learning paused.'})[operation]||'';
          }catch{
            if(!active())return;
            status.replaceChildren(node('span','Could not confirm this version. '),button('Reload learning',()=>void update('open')));
            modal.scrollTop=0;
          }finally{
            clearTimeout(limit);waiting=false;root.inert=false;
            if(request===req){request=null;back.disabled=false;}
          }
        }
      }
      function renderHome(item,result){
        const id=item.id,stamp=result.home.stamp;
        const workspace=node('section'),drafts=node('section'),preferences=node('section');
        const lifetime=new AbortController();
        const live=()=>visible()&&chosen===id&&workspace.isConnected&&!lifetime.signal.aborted;
        let dirty=false,writing=false;
        dashboard={
          leave(){
            if(writing)return false;
            return !dirty||window.confirm('Discard the unsaved prompt?');
          },
          dispose:()=>lifetime.abort()
        };
        async function send(operation,extra={}){
          if(!live())throw Error('closed');
          const ctl=new AbortController(),abort=()=>ctl.abort();
          lifetime.signal.addEventListener('abort',abort,{once:true});
          const limit=setTimeout(abort,15000);
          try{
            const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
              signal:ctl.signal,headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
              body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,action:'specialist_dashboard',operation,kind:id,stamp,...extra})});
            const data=await response.json(),s=data.state;
            if(!live())throw Error('closed');
            if([401,403].includes(response.status)){modal.close();throw Error('closed');}
            if(!response.ok||data.ok!==true)throw Object.assign(Error('unconfirmed'),{status:response.status});
            if(s?.owner!==owner||s.agent!==agent||s.cid!==cid||s.scope!==scope||s.kind!==id||s.stamp!==stamp){
              modal.close();throw Error('closed');
            }
            return s;
          }finally{clearTimeout(limit);lifetime.signal.removeEventListener('abort',abort);}
        }
        activity=node('section');activity.tabIndex=-1;activity.setAttribute('aria-live','polite');
        function hardware(kind,record=null){
          handoff(()=>{
            const api=kind==='unit'?window.VP3HardwareOwnedV1:kind==='store'?window.VP3HardwareStoreV1:window.VP3HardwareBuildsV1;
            if(!api?.open)return false;
            if(kind==='proposal')return api.preview?.(record,launcher)===true;
            void api.open(launcher,kind==='build'?record:kind==='unit'?(record?{id:record}:{}):record||{});
            return true;
          });
        }
        const launch=button(id==='github'?'Open GitHub workspace ↗':'Open workspace',()=>{
          if(id==='hardware'){hardware('build');return;}
          handoff(()=>window.VP3AgentActivityHub?.openSpecialist?.(id,launcher,{
            label:item.name,focusReturn:launcher,fullReport:reports.has(id)})===true);
        },'vp3-d-primary');
        function reveal(el){
          el.closest('details.vp3-home-fold')?.setAttribute('open','');
          el.scrollIntoView({block:'nearest'});
        }
        const jump=button('My prompts',()=>{reveal(drafts);drafts.focus({preventScroll:true});drafts.scrollIntoView({block:'start'});});
        const sources=node('div','','vp3-source'),tool=node('div','','vp3-bench');
        const top=row(launch,jump);
        workspace.append(top,sources,tool);
        drafts.tabIndex=-1;
        const note=hint('');note.setAttribute('role','status');
        const list=node('div','','vp3-prompt-list'),editHost=node('div','','vp3-prompt-edit');
        const add=button('Add prompt',()=>editPrompt());
        drafts.append(node('h3','Start in Chat'),hint('Choose a prompt to put it in Chat. You decide when to send.'),list,add,editHost,note);
        function stage(text,target=note){
          if(!live()||request||!dashboard.leave())return;
          if(chat()?.stageSpecialistPrompt?.(text,cid)===true){
            modal.close();document.getElementById('chatInput')?.focus();
          }else{
            target.textContent='Chat is busy or has a draft. Finish it first. Your message is unchanged.';
            reveal(target);
          }
        }
        const starters=examples[id].map(([title,text],i)=>({id:'starter-'+(i+1),title,text}));
        let saved=result.prompts;
        const custom=()=>saved.items.filter(v=>!v.id.startsWith('starter-'));
        function drawPrompts(message='',focus=''){
          list.replaceChildren();list.hidden=false;editHost.replaceChildren();note.textContent=message;
          dirty=false;add.hidden=!saved.editable;add.disabled=custom().length>=10;
          let focusTarget=add;
          const records=starters.map(v=>saved.items.find(p=>p.id===v.id)||v).concat(custom());
          for(const entry of records){
            const use=button(entry.title,()=>stage(entry.text),'vp3-prompt-use');
            use.title=entry.text;use.dataset.promptId=entry.id;
            const line=node('div','','vp3-prompt-line');
            line.append(use);
            if(saved.editable){
              const edit=button('Edit',()=>editPrompt(entry));
              edit.setAttribute('aria-label','Edit '+entry.title);line.append(edit);
              if(focus===entry.id)focusTarget=use;
            }
            list.append(line);
          }
          if(!saved.editable)note.textContent='Your saved prompt format needs a newer version of VP3. The original prompts are available.';
          else if(add.disabled)note.textContent+=(message?' ':'')+'You have 10 personal prompts. Edit or remove one to add another.';
          if(focus){if(focusTarget.disabled)focusTarget=list.querySelector('button');focusTarget.focus();reveal(focusTarget);}
        }
        function editPrompt(entry={id:'',title:'',text:''}){
          if(!live()||!saved.editable||!dashboard.leave())return;
          if(!entry.id&&custom().length>=10){reveal(note);return;}
          list.hidden=true;add.hidden=true;note.textContent='';editHost.replaceChildren();
          const titleInput=node('input'),area=node('textarea'),count=node('small');
          titleInput.type='text';titleInput.autocomplete='off';titleInput.value=entry.title;
          area.rows=4;area.value=entry.text;
          const titleLabel=node('label','Button name'),textLabel=node('label','Prompt');
          titleLabel.append(titleInput);textLabel.append(area);
          const save=button('Save prompt',()=>void submit('save_prompt'),'vp3-d-primary');
          const cancel=button('Cancel',()=>drawPrompts('',entry.id||'add'));
          const toolbar=row(save,cancel),review=node('div');
          const starter=entry.id.startsWith('starter-');
          if(entry.id&&saved.items.some(p=>p.id===entry.id)){
            const remove=button(starter?'Restore original':'Delete prompt',()=>{
              review.replaceChildren(hint(starter?'Restore the original button and text?':'Remove this prompt from your devices?'),
                row(button(starter?'Confirm restore':'Confirm delete',()=>void submit('remove_prompt')),
                  button('Keep prompt',()=>{review.replaceChildren();remove.focus();})));
              review.querySelector('button').focus();
            });
            toolbar.append(remove);
          }
          const explain=hint('Saved privately for '+item.name+' and this agent across your devices.');
          editHost.append(titleLabel,textLabel,count,explain,toolbar,review);
          let conflict=false;
          function changed(){
            const n=Array.from(area.value.trim()).length,m=Array.from(titleInput.value.trim()).length;
            count.textContent=m+'/56 name · '+n+'/1200 prompt';
            save.disabled=conflict||!n||!m||n>1200||m>56;
            dirty=titleInput.value!==entry.title||area.value!==entry.text||(!entry.id&&!!entry.text);
          }
          area.addEventListener('input',changed);titleInput.addEventListener('input',changed);changed();
          reveal(editHost);titleInput.focus();
          async function submit(operation){
            if(writing||!live())return;
            const fields={prompt_revision:saved.revision,prompt_id:entry.id};
            if(operation==='save_prompt')Object.assign(fields,{title:titleInput.value.trim(),text:area.value.trim()});
            writing=true;editHost.inert=true;note.textContent='Saving…';
            try{
              const next=(await send(operation,fields)).prompts;
              if(!next?.editable||!Array.isArray(next.items)||![saved.revision,saved.revision+1].includes(next.revision))throw Error('unconfirmed');
              saved=next;
              drawPrompts(operation==='remove_prompt'?(starter?'Original restored.':'Prompt deleted.'):'Prompt saved.',
                operation==='remove_prompt'?'add':entry.id||saved.items.at(-1).id);
            }catch(e){
              if(!live())return;
              note.textContent=e.status===422?'Check your prompt name, length and available space.':
                'Save could not be confirmed. Your edits are still here. Check the latest prompts before retrying.';
              if(e.status===409){
                note.textContent='Your prompts changed on another device. Your edits are still here.';
                conflict=true;save.disabled=true;review.replaceChildren(button('Compare latest',async()=>{
                  if(writing)return;
                  try{
                    const next=(await send('prompts')).prompts;
                    if(!next?.editable||!live()||!editHost.contains(area))return;
                    const original=next.items.find(v=>v.id===entry.id)||starters.find(v=>v.id===entry.id);
                    review.replaceChildren(hint(original?'Latest saved version':'Review the latest list.'),
                      node('strong',original?.title||''),node('p',original?.text||''),
                      row(button('Load latest prompts',()=>{if(dashboard.leave()){saved=next;drawPrompts('Latest prompts loaded.','add');}})));
                    if(next.items.filter(v=>!v.id.startsWith('starter-')).length<10)
                      review.lastChild.append(button('Keep mine as new',()=>{
                        const copy={id:'',title:titleInput.value,text:area.value};
                        dirty=false;saved=next;editPrompt(copy);
                      }));
                    reveal(review);
                  }catch{note.textContent='Reopen this specialist to check current access. Copy your edits first.';}
                }));
              }
              reveal(note);
            }finally{writing=false;editHost.inert=false;}
          }
        }
        drawPrompts();
        preferences.append(node('h3','Preferences'),hint(item.mode==='proactive'?
          'Proactive · Can look for work within your permissions.':'On request · Works when you ask.'),
          row(button('Improve replies',()=>openLearning(item)),button('Specialist settings',()=>settings(id))));
        result.title=item.name;mountHome(body,result,id,{workspace,activity,drafts,preferences});
        if(!workspace.isConnected)throw Error('Invalid layout');
        back.focus({preventScroll:true});
        const moduleUrl=new URL('../agent-discovery-tools-v1.js',url);
        moduleUrl.searchParams.set('v',result.tools_version);
        const mount=async()=>{
          tool.replaceChildren(hint('Loading tools…'));
          try{
            const {mountDashboard}=await import(moduleUrl.href);
            if(live())mountDashboard({id,top,sources,tool,send,live,stage,node,hint,button,row,reveal,hardware,
              partners:id==='hardware'?Object.fromEntries(directory.items.filter(other=>['research','coding','commerce'].includes(other.id))
                .map(other=>[other.id,text=>openLearning(other,text)])):null,
              learn:text=>openLearning(item,text),
              save:saved.editable?(title,text)=>editPrompt({id:'',title,text}):null,
              openList:listId=>handoff(()=>window.VP3AgentActivityHub?.openTaskList?.(listId)===true)});
          }catch{
            if(live())tool.replaceChildren(hint('Dashboard tools could not load. You can still use your prompts or workspace.'),button('Retry tools',mount));
          }
        };
        void mount();
      }
      async function load(item=null,pin='',overview=false){
        if(!visible()||request)return;
        returnToOverview=false;
        const req=new AbortController(),limit=setTimeout(()=>req.abort(),15000);
        dashboard?.dispose();dashboard=null;request=req;activity=null;
        const change=pin?{kind:pin,pinned:!directory.pins.includes(pin),directory_revision:directory.revision,stamp:directory.stamp}:{};
        if(!pin){
          body.replaceChildren();back.hidden=!item;title.textContent=item?.name||'My specialists';
        }
        status.textContent=pin?'Saving…':'Loading…';body.inert=true;back.disabled=true;
        try{
          const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:req.signal,
            headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
            body:JSON.stringify({owner,agent,cid,scope,csrf_token:csrf,...(overview?{action:'specialist_learning',operation:'overview'}:item?{action:'specialist_dashboard',operation:'open',kind:item.id}
              :{action:'home_directory',operation:pin?'pin':'list',...change})})});
          const data=await response.json(),result=data.state;
          if(!visible()){modal.close();return;}
          if(!response.ok||data.ok!==true||result?.owner!==owner||result.agent!==agent||result.cid!==cid||result.scope!==scope)
            throw Error('Unconfirmed');
          status.textContent='';body.inert=false;back.disabled=false;modal.scrollTop=0;
          if(overview){renderOverview(result.overview,overview);return;}
          if(item){
            if(!Object.hasOwn(examples,item.id)||result.home?.kind!==item.id||!result.home.stamp||
              result.kind!==item.id||result.stamp!==result.home.stamp||!Array.isArray(result.prompts?.items)||
              !Number.isSafeInteger(result.prompts.revision)||!/^[a-f0-9]{16}$/.test(result.tools_version)||
              !Number.isSafeInteger(result.home.revision))throw Error('Unknown home');
            chosen=item.id;renderHome(item,result);
          }else{
            const d=result.directory;
            if(!Array.isArray(d?.items)||!d.items.every(i=>i?.name&&typeof i.name==='string'&&typeof i.label==='string'&&
                (Object.hasOwn(examples,i.id)||Object.hasOwn(native,i.id)))||new Set(d.items.map(i=>i.id)).size!==d.items.length||
                !Array.isArray(d.pins)||new Set(d.pins).size!==d.pins.length||!d.pins.every(id=>d.items.some(i=>i.id===id))||
                !Number.isSafeInteger(d.revision)||d.revision<0||!d.stamp||typeof d.editable!=='boolean'||
                pin&&(d.revision!==directory.revision+1||d.stamp!==directory.stamp||d.pins.includes(pin)!==change.pinned))
              throw Error('Unconfirmed list');
            directory=d;renderList(pin||chosen);chosen='';
            if(target){
              const incoming=target;target=null;
              const selected=d.items.find(i=>i.id===incoming.kind);
              if(incoming.improvements)queueMicrotask(()=>void improvements());
              else if(selected)queueMicrotask(()=>openLearning(selected,'',incoming.reply,incoming.focus||''));
            }
          }
        }catch{
          if(!visible())return;
          directory=null;activity=null;title.textContent='My specialists';back.hidden=true;
          status.textContent=pin?'Could not confirm your pins. Reload the list to check what was saved.':
            'Could not verify this view. Check your connection or specialist access.';
          const retry=button('Reload list',()=>void load());body.replaceChildren(row(retry));modal.scrollTop=0;
        }finally{
          clearTimeout(limit);request=null;back.disabled=false;body.inert=false;
          if(visible())refresh();
        }
      }
    }
    return ()=>{clearReview();active?.close();};
  }
  const closeDirectory=installDirectory();
  window.VP3Discovery=Object.freeze({open,imageControls,mountHome,refresh:()=>sync(),practiceCard:(lesson,save)=>trialCard({activity:lesson.activity,lesson,from:lesson.from},save),ready:()=>!!state?.trial&&state.cid===current()});
  if(current())void sync();
})();
