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
  function clear(){
    serial++;inflight?.abort();inflight=null;busy=false;content.inert=false;clearTimeout(timer);
    state=null;bar.hidden=true;pill.textContent='Focus & Curiosity';panel.close();content.replaceChildren();notice.textContent='';
  }
  function schedule(){
    clearTimeout(timer);
    if(!document.hidden)timer=setTimeout(()=>{if(panel.open||busy)schedule();else void sync();},75000);
  }
  function updateBar(){
    const ready=!!state?.trial;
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
      notice.textContent='Saving…';content.inert=true;
    }
    try{
      const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:request.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},body:JSON.stringify(payload)});
      const data=await response.json();
      if(sent!==serial||cid!==current())return;
      if(!response.ok||data.ok!==true){
        if([401,403,409].includes(response.status)){
          const wasOpen=panel.open;clear();
          if(wasOpen&&response.status===409){void sync();return;}
          return;
        }
        throw Error(response.status===422?'Check your topic or choice.':'The current activity could not be verified.');
      }
      const s=data.state;
      if(s?.cid!==cid||s.owner!==owner||s.agent!==agent||!Number.isSafeInteger(s.revision)||!Array.isArray(s.responses)
        ||typeof s.scope!=='string')throw Error('Refresh this Chat to check the current activity.');
      state=s;updateBar();
      if(panel.open)render(success);
      if(change)window.dispatchEvent(new Event('vp3:discovery-updated'));
      return true;
    }catch(error){
      if(sent!==serial)return;
      if(change)notice.textContent=error.message==='Check your topic or choice.'?error.message:'Save could not be confirmed. Close and reopen to check.';
      else {state=null;bar.hidden=true;content.replaceChildren();notice.textContent='Could not load this activity. Please try again.';}
    }finally{
      clearTimeout(limit);
      if(sent===serial){busy=false;inflight=null;content.inert=false;schedule();}
    }
  }
  async function open(){
    if(!current()||busy||panel.open)return;
    state=null;notice.textContent='Checking your latest activity…';content.replaceChildren();panel.showModal();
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
  function trialCard(trial){
    const a=trial.activity,section=node('section','','vp3-d-activity');
    const formats={lab:'Interactive comparison',visual:'Visual study',story:'What if'};
    section.append(node('small',formats[a.kind]+' · '+a.topic),node('h3',a.title),node('p',a.why));
    const names={chat:'Your Chat',tasks:'Tasks & Lists',media:'Media',planning:'Planning',research:'Research',canvas:'Canvas Apps',github:'GitHub'};
    const lesson=trial.lesson;
    const lessonBox=node('div','','vp3-d-lesson');
    lessonBox.append(node('strong','Something to try'),node('p',lesson.share),node('p',lesson.teach));
    section.append(lessonBox);
    if(a.kind==='visual')section.append(illustration(a));
    const why=node('details');why.append(node('summary','Why this idea?'),
      hint('Based on '+trial.from.map(id=>names[id]||id).join(' + ')),
      node('b','What you might want to learn'),node('p',lesson.learning_goal),
      node('b','What I’m curious about'),node('p',lesson.learn_about_owner));
    section.append(why);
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
    section.append(cards,out,hint('Trying this stays on this device. Share a reaction to save it with this agent. More and Different include your selected option'+(a.kind==='lab'?' and slider settings':'')+'.'));
    const send=answer=>void sync({action:'answer',answer,id:trial.id,choice,weights},'Saved for this topic. Change or forget your reaction below.');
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
    box.append(hint('Only your last 12 reactions are kept here. Up to six recent choices guide Curiosity, Brainstorm and OB1. They don’t authorize actions.'));
    if(!state.responses.length)box.append(hint('No reactions saved.'));
    for(const r of state.responses){
      const item=node('article'),select=node('select');
      select.setAttribute('aria-label','Reaction to '+r.title);
      for(const [key,label] of Object.entries(reactions))select.add(new Option(label,key));
      select.value=r.answer;
      item.append(node('b',r.title),hint([r.topic,r.choice,...(r.priorities||[]).map(p=>p.label+' '+p.weight+'/10')].filter(Boolean).join(' · ')));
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
  function render(status){
    notice.textContent=status;content.replaceChildren();
    if(state.trial)content.append(trialCard(state.trial));
    content.append(focusSection());
    const controls=node('section');
    controls.append(node('h3','Curiosity'),hint(state.paused?'Activities are paused.':'Your agent can design a visual, comparison or what-if during normal background reviews. At most one new activity a day. No response is required.'),
      hint('Curiosity draws on your private Chat and permitted specialist activity. You can optionally correct the direction here.'),
      button(state.paused?'Resume activities':'Pause activities',()=>void sync({action:state.paused?'resume':'pause'},state.paused?'Activities resumed.':'Activities paused.')));
    const override=node('details');override.append(node('summary',state.goal?'Learning goal · '+state.goal:'Suggest a different learning goal'));
    const field=node('input');field.setAttribute('aria-label','Optional learning goal');field.placeholder='What would you like to learn?';field.maxLength=120;field.value=state.goal||'';
    const saveGoal=button('Save goal',()=>{if(field.value.trim())void sync({action:'goal',topic:field.value.trim()},'Your goal will guide the next review.');});
    const options=row(saveGoal);
    if(state.goal)options.append(button('Use Chat & specialists',()=>void sync({action:'clear_goal'},'Back to learning from your activity.')));
    override.append(field,options);controls.append(override);
    content.append(controls,feedback());panel.scrollTop=0;
  }
  window.addEventListener('stonefellow:chat-context-changing',clear);
  window.addEventListener('vp3:chat-context-ready',()=>{clear();void sync();});
  window.addEventListener('vp3:participant-selection-changed',()=>{clear();if(current())void sync();});
  window.addEventListener('vp3:chat-canvas-view-changed',updateBar);
  window.addEventListener('pagehide',clear);
  document.addEventListener('visibilitychange',()=>{if(document.hidden){clearTimeout(timer);}else if(!panel.open)void sync();});
  panel.addEventListener('close',()=>{content.replaceChildren();if(!busy&&current())void sync();});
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
    box.append(summary,hint('Share the image title and your choice only. The prompt and image stay here.'),select,share,status);caption.append(box);
  }
  window.VP3Discovery=Object.freeze({open,imageControls,ready:()=>!!state?.trial&&state.cid===current()});
  if(current())void sync();
})();
