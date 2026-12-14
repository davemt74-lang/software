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
    resetPosts();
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
      state=s;updateBar();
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
      else {resetPosts();state=null;bar.hidden=true;content.replaceChildren();notice.textContent='Could not load this activity. Please try again.';}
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
      :{focus:'Current focus',activities:'Automatic activities',goal:'Learning goal',feedback:'What you shared'};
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
    const title=kind==='education'?'Education':'Curiosity';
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
  window.VP3Discovery=Object.freeze({open,imageControls,mountHome,refresh:()=>sync(),practiceCard:(lesson,save)=>trialCard({activity:lesson.activity,lesson,from:lesson.from},save),ready:()=>!!state?.trial&&state.cid===current()});
  if(current())void sync();
})();
