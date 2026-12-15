(() => {
  'use strict';
  const node=(tag,text,cls)=>{
    const element=document.createElement(tag);
    if(cls)element.className=cls;
    if(text)element.textContent=text;
    return element;
  };
  const button=(text,fn)=>{
    const b=node('button',text);
    b.type='button';
    b.addEventListener('click',event=>{if(event.isTrusted&&b.isConnected)fn();});
    return b;
  };
  const field=(box,label,element,value)=>{
    const row=node('label',label);
    element.setAttribute('aria-label',label);
    element.required=true;
    if(value!==undefined)element.value=value;
    row.append(element);box.append(row);return element;
  };
  const input=maxLength=>Object.assign(node('input'),{maxLength});
  const area=()=>Object.assign(node('textarea'),{rows:3,maxLength:650});
  const options=entries=>{
    const select=node('select');
    for(const [v,name] of entries)select.add(new Option(name,v));
    return select;
  };
  const requirements={answer:'Written answer',photo:'Photo and note',file:'File and note',confirm:'Yes or No',estimate:'Estimate in USD'};
  const statuses={moved:'Moved to follow-up',waiting:'Waiting for earlier work',assigned:'Assigned',ready:'Your approval needed',attention:'Choose a phone',
    active:'In progress',question:'Question',blocked:'Blocked',stalled:'No recent progress',overdue:'Overdue',review:'Ready for review',
    approved:'Approved',offered:'Open offer',recovery:'Reassign in Phone tasks',closed:'Closed outside review',skipped:'Skipped'};
  const personName=(people,p)=>p.name+(people.filter(x=>x.name===p.name).length>1?' · '+p.binding.device_id.slice(0,6):'');
  const choose=(people,who)=>{
    const list=options([['','Choose a phone'],...people.map(p=>[p.binding.device_id,personName(people,p)+' · '+p.load.open+' open'])]);
    const matches=people.filter(p=>p.name.normalize('NFKC').toLowerCase()===who?.normalize('NFKC').toLowerCase());
    if(matches.length===1)list.value=matches[0].binding.device_id;
    return list;
  };
  const find=(people,list)=>people.find(p=>p.binding.device_id===list.value);
  const valid=(field,max=1000)=>{
    const text=field.value.trim();
    if(!text||new TextEncoder().encode(text).length>max){
      field.setCustomValidity('Enter text up to '+max+' bytes.');field.reportValidity();field.setCustomValidity('');return false;
    }
    return true;
  };
  const startLabel=s=>s.after===0?'At project start':s.after===-1?'After all previous steps':
    'After step '+s.after+(s.when==='always'?' approval':' · '+(s.when==='yes'?'Yes':'No'));
  const issue=(status,err)=>{
    status.textContent=err.status===429?'A phone or project limit was reached. Check current assignments.':
      err.status===409?'An assignment or permission changed. Reopen Phone tasks to review it.':
      err.status===403?'Check Main Feed access and request permission on both phones.':
      'Could not confirm the result. Refresh Phone tasks before retrying.';
    status.scrollIntoView({block:'nearest'});
  };

  // These drafts are local to the open review. Never infer permission to send,
  // share a prior reply or supply attachments from another phone.
  function repair(who,subject,estimator){
    return {title:subject.charAt(0).toUpperCase()+subject.slice(1),steps:[
      {label:'Inspect the problem',who,message:'Inspect '+subject+'. Share a photo and describe what you find.',need:'photo',after:0},
      {label:'Get a repair estimate',who:estimator,message:'Estimate the cost to repair '+subject+'. Start with the total in USD and explain what it covers.',need:'estimate',after:1},
      {label:'Complete the approved repair',who,message:'Arrange the approved repair for '+subject+'. Send a photo of the finished work and a completion note.',need:'photo',after:2,hold:true}
    ]};
  }
  function recurring(line){
    const days=['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
    const m=/^every (day|week|month|monday|tuesday|wednesday|thursday|friday|saturday|sunday) at (1[0-2]|[1-9])(?::([0-5]\d))?\s*(am|pm),?\s+(.+)$/i.exec(line);
    if(!m)return null;
    const unit=m[1].toLowerCase(),day=days.indexOf(unit),date=new Date();
    date.setHours(Number(m[2])%12+(m[4].toLowerCase()==='pm'?12:0),Number(m[3]||0),0,0);
    if(day>=0)date.setDate(date.getDate()+(day-date.getDay()+7)%7);
    if(date.getTime()<=Date.now())date.setDate(date.getDate()+(day>=0?7:1));
    const plan={original:line,action:'schedule',start:date.getTime()/1000,count:4,repeat:unit==='day'?'daily':unit==='month'?'monthly':'weekly'};
    const closing=/^(?:have|ask) (.{1,60}?) (?:to )?complete (?:the )?(.{1,78}?inspection),? submit photos? and report anything that needs repair[.,] get (?:an? )?(?:estimates?|quotes?) from (.{1,60}?) (?:when|if) (?:necessary|needed)(?:[.,] ask me before approving any expenses)?$/i.exec(m[5]);
    if(closing){
      const [,who,subject,estimator]=closing;
      return {builder:{...plan,title:subject.charAt(0).toUpperCase()+subject.slice(1),steps:[
        {label:'Closing inspection',who,message:'Complete the '+subject+'. Share a photo and report any issues in your note.',need:'photo',after:0,hours:2},
        {label:'Check for repairs',who,message:'Does anything need repair? Start with Yes or No and describe any issues.',need:'confirm',after:1,hours:2},
        {label:'Get a repair estimate',who:estimator,message:'Provide a repair estimate for the '+subject+'. Start with the total in USD. Ask for details if needed. Do not spend any money.',need:'estimate',when:'yes',after:2},
        {label:'Review repair plan',who,message:'Confirm the next steps for the repair. This is not permission to spend money.',need:'answer',after:3,hold:true}
      ]}};
    }
    const draft=interpret(m[5],false)?.builder;
    return draft?.steps?{builder:{...draft,...plan}}:null;
  }
  function interpret(line,allowSchedule=true){
    if(allowSchedule&&/^every /i.test(line))return recurring(line);
    if(/^(?:show|open)(?: my)? (?:phone )?project (?:schedules|templates)$/i.test(line))return {library:true};
    if(/^(?:show|open)(?: my)? phone projects$/i.test(line))return {projects:true};
    if(/^(?:start|create|plan)(?: a)? (?:new )?phone project$/i.test(line))return {builder:{}};
    const match=/^(?:have|ask) (.{1,60}?) (?:to )?(?:inspect|check) (.{1,115}?)(?:,? (?:and |then )?)get (?:a |an )?(?:repair )?(?:estimate|quote) from (.{1,60}?)(?:,? (?:and |then )(?:let me approve|wait for my approval|ask me to approve).*)?$/i.exec(line);
    if(match)return {builder:{...repair(match[1],match[2],match[3]),original:line}};
    const parts=line.replace(/^(?:phone )?project\s*[:–-]\s*/i,'').split(/,?\s+then\s+/i);
    if(parts.length<2||parts.length>8)return null;
    const steps=[];
    for(const part of parts){
      const step=/^(?:ask (.{1,60}?) to|have (.{1,60}?)) ((?:check|inspect|review|confirm|submit|take|collect|send|book|contact|arrange|verify|pick up|repair|report|finish|clean|deliver)\b.+)$/i.exec(part);
      if(!step)return null;
      const text=step[3];
      steps.push({who:step[1]||step[2],label:text.slice(0,75),message:text,after:steps.length,
        need:/\b(photo|picture)\b/i.test(text)?'photo':/\b(file|document)\b/i.test(text)?'file':'answer'});
    }
    return {builder:{title:steps[0].label,steps,original:line}};
  }

  const duration=seconds=>{
    if(seconds<60)return seconds+'s';
    const minutes=Math.round(seconds/60);
    return minutes<60?minutes+' min':Math.floor(minutes/60)+'h '+minutes%60+'m';
  };
  const changes={collect:'Ask for details up front',timing:'Adjust the deadline',parallel:'Start preparation earlier'};
  const reasons={undo:'You restored the original workflow.',declined:'You dismissed this suggestion.',
    regression:'VP3 restored the original workflow after two consecutive setbacks.'};
  const note=(box,text)=>box.append(node('small',text));
  const actions=box=>{const row=node('div',null,'lesson-actions');box.append(row);return row;};
  function learn(box,request,open,stage){
    box.className='project-learning project-list';
    const status=node('p','Reviewing completed work…');
    status.setAttribute('role','status');
    const list=node('div');
    box.append(node('h3','Project learning'),status,list);
    let state,busy=false;
    const act=async(decision,args={})=>{
      if(busy||!box.isConnected)return;
      busy=true;box.setAttribute('aria-busy','true');
      try{
        const result=await request(decision,{revision:state?.revision,token:state?.token,...args});
        if(!box.isConnected)return;
        if(decision==='transfer'){
          if(!stage(result.prompt))status.textContent='Your Chat draft is safe. Finish it and try again.';
          else return;
        }else{
          state=result;
          paint(args.key);
          status.textContent=state.paused?'Learning is paused. Your assignments continue as scheduled.':
            state.count+' eligible '+(state.count===1?'project':'projects')+' · Private to this Main Feed';
        }
      }catch(error){
        if(!box.isConnected)return;
        if(error.status===503)status.textContent='Learning is unavailable. Check Admin → Database Upgrade.';
        else if(decision==='transfer'&&error.status===403)status.textContent='This specialist is unavailable. Check your specialist settings.';
        else if(error.status===429)status.textContent='Undo an active strategy before approving another.';
        else{
          list.replaceChildren(button('Review again',()=>act('review')));
          status.textContent=error.status===409?'Your evidence or settings changed. Review the latest results.':'Could not load this review. Try again.';
        }
      }finally{busy=false;box.removeAttribute('aria-busy');}
      if(box.isConnected)status.scrollIntoView({block:'nearest'});
    };
    function paint(focus){
      list.replaceChildren();
      const top=actions(list);
      top.append(button(state.paused?'Resume learning':'Pause learning',()=>act(state.paused?'resume':'pause')),
        button('Forget learning',()=>{
          if(window.confirm('Clear strategies and exclude past projects from learning? Your projects and tasks will stay intact.'))void act('forget');
        }));
      if(state.paused){
        note(list,'Projects worked on while paused are excluded when you resume.');return;
      }
      note(list,'VP3 reviews up to 48 recent starts plus active evidence with current permissions. Suggestions need three matching projects and at least two affected examples.');
      if(!state.groups.length){
        list.append(node('p','Finish a project and approve its steps to see the first review.'));return;
      }
      for(const g of state.groups){
        const {key,active,proposals,issues,observations}=g;
        const card=node('details',null,'project-card');
        card.open=focus?focus===key:state.groups.length===1;
        const heading=node('summary'),name=node('span');
        name.append(node('strong',g.title));
        note(name,observations.length+' completed · '+issues.reduce((n,x)=>n+x.corrections,0)+' corrections');
        heading.append(name,node('b',active?'Approved':g.suspended?'Suspended':g.retired?'Original':proposals.length?'Review':'Observing'));
        card.append(heading);list.append(card);
        if(g.decision){
          const totals=Object.entries(g.decision.totals).filter(([,n])=>n).map(([k,v])=>v+' '+k).join(' · ');
          if(totals)note(card,g.decision.label+' · '+totals);
        }
        if(g.suspended){
          card.append(node('p','Some evidence expired or is no longer available. This strategy cannot be reused.'),
            button('Undo strategy',()=>act('undo',{key})));
        }else if(active?.branches){
          note(card,'A/B comparison · '+active.instruction);
          for(const r of Object.values(g.decision.contexts)){
            const plan=active.branches[r.context];
            note(card,r.summary);
            if(plan)card.append(button('Draft '+r.label.toLowerCase()+' project',()=>{if(!busy)open({steps:plan.steps,active:plan});}));
          }
          note(card,'Open Specialists → Improvements to review the evidence or approve a strategy.');
          card.append(button('Stop test and undo',()=>act('undo',{key})));
        }else if(active){
          const a=node('article',null,'lesson-plan'),r=active.results;
          a.append(node('strong',changes[active.kind]+' · Step '+active.step),node('p',active.instruction));
          note(a,'Original average '+duration(r.baseline)+' · '+(r.actual===null?'No completed trials':'Trial average '+duration(r.actual)));
          note(a,r.good+' clean trials · '+r.problems+' setbacks. Two consecutive setbacks restore the original workflow.');
          note(a,'A correction, blocker, question or late answer counts as a setback. Parallel work also needs to finish faster.');
          const use=button('Use approved plan',()=>{if(!busy)open({steps:active.steps,active});});
          use.className='project-primary';a.append(use);
          note(a,'Choose phones and review each message before starting.');
          a.append(button('Undo strategy',()=>act('undo',{key})));
          const share=node('details',null,'lesson-transfer');
          share.append(node('summary','Adapt for another specialist'));
          note(share,'Open an editable Chat draft with the method only. Project details stay private.');
          const targets=actions(share);
          for(const [target,label] of [['tasks','Tasks & Lists'],['planning','Planning & Scheduling'],['operator','Operator']]){
            targets.append(button(label,()=>act('transfer',{key,target})));
          }
          a.append(share);card.append(a);
        }else if(g.retired){
          card.append(node('p',reasons[g.retired]),button('Review suggestions again',()=>act('reconsider',{key})));
        }else if(proposals.length){
          proposals.forEach((p,option)=>{
            const a=node('article',null,'lesson-plan');
            a.append(node('strong',changes[p.kind]+' · '+p.label),node('p',p.instruction));
            const replay=node('details',null,'lesson-transfer');
            replay.append(node('summary','Private replay · '+p.affected+' of '+p.observed+' projects'));
            note(replay,p.kind==='collect'?'The checklist covers '+p.hits+' details requested in corrections. Time savings are unknown.':
              p.kind==='timing'?'The longer deadline would have covered '+p.affected+' late submissions. This does not speed up the work.':
              'Estimated total saving of '+duration(p.seconds)+' if these steps were independent. Check that both can safely start together.');
            note(replay,'Estimate from previous work. Approval saves an option for future drafts. Nothing is sent.');
            const accept=button('Approve strategy',()=>act('approve',{key,option}));
            accept.className='project-primary';replay.append(accept);a.append(replay);card.append(a);
          });
          card.append(button('Dismiss suggestions',()=>act('decline',{key})));
        }else if(observations.length<3){
          note(card,'Complete '+(3-observations.length)+' more with the same steps and rules for a comparison.');
        }else note(card,'No repeated issue has a supported change yet.');
        for(const i of issues){
          const row=node('article');
          row.append(node('strong',i.step+' · '+i.label));
          note(row,i.observed+' observed · '+i.corrections+' corrections · '+i.questions+' questions · '+i.blocks+' blockers · '+i.late+' late');
          note(row,'Average time · '+duration(i.work)+' to submit · '+duration(i.review)+' in review');
          card.append(row);
        }
        if(observations.length){
          const examples=node('details',null,'lesson-transfer');
          examples.append(node('summary','Completed projects'));
          for(const item of observations){
            note(examples,item.title+' · '+new Date(item.finish*1000).toLocaleDateString()+' · '+duration(item.duration)+(item.skipped?' · '+item.skipped+' skipped':''));
          }
          card.append(examples);
        }
      }
    }
    void act('review');
  }

  function compose(box,people,draft,submit,request){
    box.className='project-editor';
    if(!people.length){box.append(node('p','Connect a phone with request permission before starting a project.'));return;}
    const form=node('form'),entries=node('div',null,'project-steps'),review=node('section',null,'project-review');
    const status=node('p');status.setAttribute('role','status');
    box.append(node('h3',draft.recovery?'Reschedule missed run':draft.edit?'Edit '+draft.edit.kind:'New project'),form,review,status);
    if(draft.original)form.append(node('p',draft.original));
    form.append(node('small','The title and step names stay private. Each phone receives its own instructions, requirements and deadline.'));
    const title=field(form,'Project title',input(160),draft.title||'');
    const mode=field(form,'Project action',options([['start','Start now'],['template','Save as template'],['schedule','Schedule project']]),draft.edit?.kind||draft.action||'start');
    mode.disabled=!!draft.edit;
    const schedule=node('section',null,'project-schedule');
    const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    schedule.append(node('strong','Run times · '+zone));
    const date=new Date(draft.start?draft.start*1000:Date.now()+3600000);
    const at=field(schedule,'First run',Object.assign(node('input'),{type:'datetime-local'}),
      new Date(date-date.getTimezoneOffset()*60000).toISOString().slice(0,16));
    const repeat=field(schedule,'Repeat project',options([['once','Once'],['daily','Daily'],['weekly','Weekly'],['monthly','Monthly']]),draft.repeat||'weekly');
    const count=field(schedule,'Number of runs',Object.assign(node('input'),{type:'number',min:'2',max:'52'}),Math.max(2,draft.count||4));
    schedule.append(node('small','Up to 52 runs. The next run is skipped if earlier work is still open. Pausing a run leaves its existing assignments open.'));
    const syncSchedule=()=>{
      at.disabled=repeat.disabled=schedule.hidden=mode.value!=='schedule';
      count.disabled=count.parentElement.hidden=schedule.hidden||repeat.value==='once';
    };
    mode.addEventListener('change',syncSchedule);repeat.addEventListener('change',syncSchedule);syncSchedule();
    if(draft.recovery){
      repeat.disabled=true;
      schedule.append(node('p','Review this one replacement. Your regular dates stay the same. Requirements and existing approval holds stay in place.'));
    }
    at.addEventListener('input',()=>at.setCustomValidity(''));
    form.append(schedule,entries);
    const rows=[];
    const add=button('Add step',()=>append({}));
    const remove=button('Remove last step',()=>{rows.pop().box.remove();buttons();});
    const buttons=()=>{add.disabled=rows.length>=8;remove.disabled=rows.length<=2;};
    function append(data){
      const n=rows.length+1,box=node('fieldset');
      box.append(node('legend','Step '+n));
      const label=field(box,'Step name',input(90),data.label||'');
      const person=field(box,'Assigned phone',choose(people,data.who));
      if(data.recipient){
        const match=people.find(p=>Object.entries(data.recipient).every(([k,v])=>p.binding[k]===v));
        person.value=match?.binding.device_id||'';
      }
      if(data.who&&!person.value)box.append(node('small','Choose the intended phone for “'+data.who+'”.'));
      const message=field(box,'Instructions to send',area(),data.recipient&&!person.value?'':data.message||'');
      if(data.recipient)person.addEventListener('change',()=>{message.value='';});
      const need=field(box,'Required response',options(Object.entries(requirements)),data.need||'answer');
      const rules=[['0','At project start']];
      if(n>2)rules.push(['-1','After all prior steps finish']);
      for(let i=1;i<n;i++)rules.push([String(i),'After step '+i+' is approved']);
      const after=field(box,'Start',options(rules),String(data.after??(n-1)));
      const when=field(box,'Which answer',options([['always','Either answer'],['yes','Yes only'],['no','No only']]),data.when||'always');
      const hours=field(box,'Hours to finish',Object.assign(node('input'),{type:'number',min:'1',max:'672'}),String(data.hours||24));
      const hold=node('input');hold.type='checkbox';hold.checked=!!data.hold;
      const prompt=node('label',null,'project-hold');
      prompt.append(hold,node('span','Ask me again before sending this step'));box.append(prompt);
      rows.push({box,label,person,message,need,after,when,hours,hold});
      const sync=()=>{
        for(const row of rows){
          const enabled=rows[Number(row.after.value)-1]?.need.value==='confirm';
          row.when.disabled=row.when.parentElement.hidden=!enabled;
          if(!enabled)row.when.value='always';
        }
      };
      need.addEventListener('change',sync);after.addEventListener('change',sync);
      entries.append(box);sync();buttons();
    }
    for(const data of draft.steps||[{},{}])append(data);
    if(draft.recovery){
      add.hidden=remove.hidden=true;
      for(const r of rows){
        r.need.disabled=r.after.disabled=r.when.disabled=true;
        if(r.hold.checked)r.hold.disabled=true;
      }
    }
    const suggestion=node('section',null,'lesson-editor');
    let active=draft.active||null;
    const shape=()=>rows.map(r=>({label:r.label.value.trim(),after:Number(r.after.value),need:r.need.value,
      when:r.when.value,hold:r.hold.checked,hours:Number(r.hours.value)}));
    const matches=(a,b)=>a.length===b.length&&a.every((step,i)=>step.label.toLowerCase()===b[i].label.toLowerCase()
      &&['need','when','after','hold','hours'].every(k=>step[k]===b[i][k]));
    function showChoice(){
      // A learning receipt authorizes one reviewed trial, never a schedule.
      mode.disabled=!!draft.recovery||!!draft.edit||!!active;
      suggestion.replaceChildren();
      suggestion.hidden=mode.value!=='start';
      if(suggestion.hidden)return;
      if(active){
        suggestion.append(node('strong',(active.comparison||'Approved strategy')+' · Step '+active.step),node('p',active.instruction));
        note(suggestion,'Keep the steps and the suggested change intact to measure this project.');
        suggestion.append(button('Stop tracking this draft',()=>{
          active=null;showChoice();status.textContent='Tracking removed. Review or edit your current steps before starting.';
        }));
      }else if(request){
        const check=button('Check approved strategies',async()=>{
          check.disabled=true;
          try{
            const state=await request('review');
            if(!check.isConnected||mode.value!=='start')return;
            const g=state.groups.find(g=>g.active&&matches(shape(),g.steps));
            if(!g){status.textContent=state.paused?'Project learning is paused.':'No approved strategy matches these steps.';return;}
            const offer=a=>suggestion.replaceChildren(node('p',(a.comparison?a.comparison+' · ':'')+'Step '+a.step+' · '+a.instruction),button('Apply to this draft',()=>{
              if(!matches(shape(),g.steps)){showChoice();return;}
              const r=rows[a.step-1],s=a.steps[a.step-1];
              if(s.message&&!r.message.value.includes(s.message)){
                if(r.message.value.length+s.message.length+1>r.message.maxLength){status.textContent='Shorten the instructions before applying the checklist.';return;}
                r.message.value=(r.message.value.trim()+' '+s.message).trim();
              }
              r.after.value=String(s.after);r.hours.value=String(s.hours);active=a;showChoice();status.textContent='';
            }));
            if(g.active.branches){
              suggestion.replaceChildren(node('strong','Which context fits this project?'));
              for(const r of Object.values(g.decision.contexts)){
                const a=g.active.branches[r.context];
                if(a)suggestion.append(button(r.label+(r.kept?' · Approved':' · Test'),()=>offer(a)));
                else note(suggestion,r.label+' · '+r.next);
              }
            }else offer(g.active);
          }catch(e){issue(status,e);}finally{check.disabled=false;}
        });
        suggestion.append(check);
      }
    }
    mode.addEventListener('change',showChoice);
    form.insertBefore(suggestion,entries);showChoice();

    const controls=node('div',null,'request-choices');
    controls.append(add,remove);
    const preview=node('button','Review project','project-primary');preview.type='submit';
    form.append(controls,preview);
    review.hidden=true;
    form.addEventListener('submit',event=>{
      event.preventDefault();
      if(!event.isTrusted||!form.isConnected||!valid(title))return;
      for(const row of rows)if(!valid(row.label)||!valid(row.message))return;
      const steps=rows.map(r=>({label:r.label.value.trim(),message:r.message.value.trim(),recipient:find(people,r.person).binding,
        after:Number(r.after.value),need:r.need.value,when:r.when.value,hold:r.hold.checked,hours:Number(r.hours.value)}));
      const action=mode.value,id=crypto.randomUUID().replaceAll('-','');
      const payload={steps,title:title.value.trim(),timezone:zone};
      const verb=draft.recovery?'Schedule replacement':action==='start'?'Start project':action==='template'?'Save template':draft.edit?'Update schedule':'Schedule project';
      if(action==='start')payload.project_id=id;
      else Object.assign(payload,{routine_id:draft.edit?.id||id,revision:draft.edit?.revision||0});
      if(draft.recovery)Object.assign(payload,draft.recovery);
      review.replaceChildren(node('h3',payload.title));
      if(action==='schedule'){
        const start=new Date(at.value);
        if(!Number.isFinite(+start)||+start<=Date.now()||+start>Date.now()+366*86400000||start.getHours()!==Number(at.value.slice(11,13))){
          at.setCustomValidity('Choose a valid local time in the next 366 days.');at.reportValidity();return;
        }
        Object.assign(payload,{start:Math.floor(+start/1000),repeat:repeat.value,count:repeat.value==='once'?1:Number(count.value)});
        review.append(node('strong',start.toLocaleString()+' · '+zone+' · '+payload.repeat+' · '+payload.count+' run'+(payload.count===1?'':'s')),
          node('p',(draft.edit?'This replaces remaining dates and resumes this schedule. '+(draft.edit.misses?.some(m=>m.retry)?'It also cancels the scheduled replacement. ':''):'')+'Each run starts automatically. Open work prevents overlapping runs.'));
      }
      review.append(node('p',action==='template'?'Only instructions and assignments are saved. No work will be sent.':
        'Later steps wait for the required approvals. No replies or files are forwarded. Approving a step never authorizes payment.'));
      if(active){
        if(!matches(steps,active.steps)||(active.kind==='collect'&&!steps[active.step-1].message.includes(active.instruction))){
          status.textContent='The steps or checklist changed. Restore them or stop tracking this draft.';
          suggestion.scrollIntoView({block:'center'});return;
        }
        if(active.kind==='parallel'&&steps[0].recipient.device_id===steps[1].recipient.device_id){
          status.textContent='Choose different phones for the parallel steps.';status.scrollIntoView({block:'nearest'});return;
        }
        payload.lesson=active.receipt;
      }
      if(active)review.append(node('strong',(active.comparison||'Tracked trial')+' · Step '+active.step+' · '+active.instruction));
      steps.forEach((s,i)=>{
        const row=node('article');
        row.append(node('strong',(i+1)+' · '+s.label),node('span',personName(people,find(people,rows[i].person))+' · '+requirements[s.need]+' · '+s.hours+'h'),
          node('small',startLabel(s)+(s.hold?' · Ask again before sending':'')),node('p',s.message));review.append(row);
      });
      const edit=button('Edit steps',()=>{form.hidden=false;review.hidden=true;status.textContent='';title.focus();});
      const confirm=button(verb,async()=>{
        if(confirm.disabled)return;
        edit.disabled=confirm.disabled=true;
        try{await submit(draft.recovery?'project_retry':'project_'+action,payload);}
        catch(e){issue(status,e);}finally{edit.disabled=confirm.disabled=false;}
      });
      confirm.className='project-primary';
      review.append(edit,confirm);form.hidden=true;review.hidden=false;
      box.scrollIntoView({block:'start'});
    });
  }


  function library(list,{routines,submit,read,build,showLibrary,visit}){
    const library=node('details',null,'project-library'),history=node('details',null,'project-history');
    library.open=!!showLibrary;
    const live=routines.filter(r=>r.state!=='finished'||r.misses?.length);
    library.append(node('summary','Templates & schedules · '+live.length));
    if(!live.length)library.append(node('p','Choose New project to save instructions or schedule future runs.'));
    const historyBody=node('div'),feedback=node('p');
    const stamp=sec=>sec?new Date(sec*1000).toLocaleString():'Start unavailable';
    history.append(node('summary','Project history'),historyBody);
    let filter=null,ticket=0;
    const showHistory=async routine=>{
      filter=routine;
      const current=++ticket;
      historyBody.replaceChildren(node('p','Loading project history…'));
      try{
        const result=await read('project_history',routine?{routine_id:routine.id}:{});
        if(current!==ticket||!historyBody.isConnected)return;
        historyBody.replaceChildren(node('strong',routine?routine.title:'Recent projects'));
        if(routine)historyBody.append(button('Show all projects',()=>showHistory(null)));
        historyBody.append(node('small','Latest 50 runs. Times include pauses. Quotes are approved estimates still shared with you. No payments are made.'));
        const patterns=Object.entries(result.patterns).map(([reason,count])=>reason+' in '+count+' runs');
        if(patterns.length)historyBody.append(node('p',patterns.join(' · '),'project-warning'));
        if(!result.runs.length)historyBody.append(node('p','No runs yet.'));
        for(const run of result.runs){
          const item=node('article');
          const elapsed=run.seconds===null?'':run.seconds<60?run.seconds+'s':Math.floor(run.seconds/3600)+'h '+Math.floor(run.seconds/60)%60+'m';
          item.append(node('strong',run.title+' · '+run.state),node('small',stamp(run.start)+(elapsed?' · '+elapsed:'')),
            node('span',run.approved+' of '+run.total+' approved'+(run.skipped?' · '+run.skipped+' skipped':'')));
          if(run.quoted_cents!==null)item.append(node('span','Quoted USD $'+(run.quoted_cents/100).toFixed(2)));
          if(run.unavailable)item.append(node('small',run.unavailable+' estimate(s) unavailable'));
          if(run.issues.length)item.append(node('small',run.issues.join(' · ')));
          item.append(button('View run',()=>visit(run.id)));historyBody.append(item);
        }
      }catch(error){issue(historyBody,error);}
    };
    history.addEventListener('toggle',()=>{if(history.open)void showHistory(filter);});
    for(const r of routines){
      const item=node('article'),keys={routine_id:r.id,revision:r.revision},controls=node('div',null,'request-choices');
      const template=r.kind==='template',cancelNote=r.misses?.some(m=>m.retry)?' This also cancels the scheduled replacement.':'';
      item.append(node('strong',r.title),node('small',template?'Template · '+r.state:'Schedule · '+r.state+(r.repeat?' · '+r.repeat:'')));
      if(r.next)item.append(node('span','Next in local time · '+stamp(r.next)),node('small','Schedule zone · '+r.zone));
      if(!template)item.append(node('small',(r.cycle-r.missed)+' started · '+r.missed+' skipped · '+(r.count-r.cycle)+' remaining'));
      if(r.state==='attention')item.append(node('p','Instructions cleared. Check permissions or limits and create a new plan.'));
      const load=async edit=>{
        try{
          const {design}=await read('project_design',keys);
          if(item.isConnected)build({...design,edit:edit?r:null,start:r.next||null,count:r.count-r.cycle,
            repeat:r.count-r.cycle===1?'once':r.repeat});
        }catch(error){issue(feedback,error);}
      };
      const action=async(op,prompt)=>{
        if(!window.confirm(prompt+cancelNote))return;
        try{await submit(op,keys);}catch(error){issue(feedback,error);}
      };
      if(['saved','scheduled','paused'].includes(r.state)){
        if(template)controls.append(button('Use template',()=>load(false)));
        controls.append(button(template?'Edit template':'Edit schedule',()=>load(true)));
        if(r.state==='scheduled')controls.append(button('Pause schedule',()=>action('project_suspend','Pause future runs? Existing assignments stay open.')));
        if(r.state==='paused'){
          if(r.next*1000>Date.now())controls.append(button('Resume schedule',()=>action('project_continue','Resume runs from '+stamp(r.next)+'?')));
          else item.append(node('small','Edit the schedule to choose a new first run.'));
        }
      }
      if(r.misses?.length){
        const box=node('details',null,'recovery-options'),queued=r.misses.find(m=>m.retry);
        box.append(node('summary',queued?'Replacement scheduled':'Missed runs · '+r.misses.length));
        box.open=!!queued||!!showLibrary;
        if(r.state==='paused')box.append(node('small','Resume this schedule before arranging a replacement.'));
        for(const m of r.misses){
          const key={...keys,miss_id:m.id,miss_revision:m.revision};
          const why={overlap:'Earlier work still open',expired:'Start window passed',backlog:'A later date was due'};
          const line=node('div',null,'recovery-slot');
          line.append(node('span',stamp(m.at)+' · '+why[m.reason]));
          if(m.retry){
            line.append(node('strong','New start · '+stamp(m.retry)),button('Cancel replacement',async()=>{
              if(!window.confirm('Cancel only this replacement run?'))return;
              try{await submit('project_retry_cancel',key);}catch(e){issue(feedback,e);}
            }));
          }else if(!queued&&r.state!=='paused')line.append(button('Reschedule missed run',async()=>{
            try{
              const plan=r.state==='scheduled'?(await read('project_design',keys)).design:null;
              const steps=m.steps.map((shape,i)=>{
                const saved=plan?.steps[i];
                return saved&&['after','need','when','hold'].every(k=>shape[k]===saved[k])?{...saved,...shape}:shape;
              });
              if(item.isConnected)build({steps,recovery:key,title:r.title,action:'schedule',repeat:'once',
                original:'Missed '+stamp(m.at)+'. Confirm each phone and its instructions. Cleared instructions need fresh entries.'});
            }catch(e){issue(feedback,e);}
          }));
          box.append(line);
        }
        item.append(box);
      }
      if(!template)controls.append(button('Compare runs',()=>{
        if(history.open)void showHistory(r);else{filter=r;history.open=true;}
        history.scrollIntoView({block:'start'});
      }));
      const label=template?'Delete template':r.state==='scheduled'||r.state==='paused'?'Stop schedule':'Remove schedule';
      controls.append(button(label,()=>action('project_remove',label+'? Existing projects and their history stay available.')));
      item.append(controls);library.append(item);
    }
    feedback.setAttribute('role','status');library.append(feedback);list.append(library,history);
  }

  function editFuture(item,s,people,decide){
    const edit=node('details',null,'project-gate project-edit');
    edit.append(node('summary','Edit upcoming step'));
    const select=field(edit,'Future recipient',choose(people));
    select.value=s.recipient||'';
    const text=field(edit,'Updated instructions',area(),select.value?s.message:'');
    select.addEventListener('change',()=>{text.value='';});
    const hours=field(edit,'New hours to finish',Object.assign(node('input'),{type:'number',min:1,max:672}),s.hours);
    const hold=field(edit,'Require approval before sending',options([['1','Yes'],['0','No']]),s.hold?'1':'0');
    hold.disabled=s.hold;
    edit.append(button('Save step',()=>{
      const p=find(people,select);
      if(!select.reportValidity()||!p||!valid(text)||!hours.reportValidity())return;
      void decide('project_edit',s,'Save step '+s.number+' for '+personName(people,p)+'? This changes only this run.',
        {message:text.value.trim(),recipient:p.binding,hours:Number(hours.value),hold:hold.value==='1'});
    }));
    item.append(edit);
  }

  function render(props){
    const {projects,people,focus,stepFocus,open,detail,submit,read,build}=props;
    const list=node('section',null,'project-list');
    library(list,props);
    if(!projects.length)return list;
    list.append(node('h3','Projects'));
    for(const project of projects){
      const row=node('details',null,'project-card');
      row.dataset.project=project.id;
      const title=node('summary'),heading=node('span');
      const moved=project.steps.filter(s=>s.followup).length,total=project.steps.length,done=project.approved+project.skipped+moved;
      const paused=project.state==='paused';
      const state=paused?'Paused':project.state==='complete'?'Complete':project.state==='stopped'?'Stopped':project.attention?project.attention+(project.attention===1?' needs review':' need review'):'In progress';
      heading.append(node('strong',project.title),node('small',project.approved+' of '+total+' approved'+(project.skipped?' · '+project.skipped+' skipped':'')+(moved?' · '+moved+' moved':'')));
      title.append(heading,node('b',state));row.append(title);
      const progress=node('progress');progress.max=total;progress.value=done;
      progress.setAttribute('aria-label','Steps finished');row.append(progress);
      row.open=open.has(project.id)||project.id===focus;
      row.addEventListener('toggle',()=>{if(row.isConnected){if(row.open)open.add(project.id);else open.delete(project.id);}});
      const status=node('p');status.setAttribute('role','status');
      const decide=async(op,s,prompt,extra={})=>{
        if(!row.isConnected||!window.confirm(prompt))return;
        try{await submit(op,{project_id:project.id,revision:project.revision,step:s?.number,...extra});}
        catch(error){issue(status,error);}
      };
      if(project.parent)row.append(button('View original project',()=>props.visit(project.parent)));
      if(project.next)row.append(node('small','Next scheduled run · '+new Date(project.next*1000).toLocaleString()));
      if(paused)row.append(node('p','Future steps are paused. Sent assignments and their deadlines stay open.'));
      for(const s of project.steps){
        const item=node('article');
        item.dataset.step=String(s.number);
        const targeted=project.id===focus&&stepFocus===s.number;
        if(targeted)item.className='project-target';
        const label=s.status==='waiting'&&s.task?'Awaiting acceptance':statuses[s.status]||s.status;
        const name=s.phone?.phone||people.find(p=>p.binding.device_id===s.recipient)?.name;
        item.append(node('strong',s.number+' · '+s.label),node('span',label+(name?' · '+name:'')),
          node('small',requirements[s.need]+' · '+s.hours+'h'+(s.task?' · Task #'+s.task:' · '+startLabel(s))));
        if(s.followup)item.append(button('View follow-up',()=>props.visit(s.followup)));
        if(s.risk)item.append(node('strong',s.risk,'project-warning'));
        if(s.extension)item.append(node('strong','More time requested · '+new Date(s.extension.until*1000).toLocaleString(),'project-warning'));
        if(s.missing)item.append(node('strong','Missing required '+s.need,'project-warning'));
        if(s.due)item.append(node('small','Due '+new Date(s.due*1000).toLocaleString()));
        if(s.reply)item.append(node('p',s.reply));
        if(s.advice)item.append(node('small',s.advice));
        if(s.phone)item.append(button(s.extension?'Review deadline':s.status==='review'?'Review submission':s.status==='approved'?'View submission':'Open task',()=>detail({task:s.task},s.phone)));
        if(s.stamp&&s.status!=='review'){
          const alert=s.risk||s.extension||s.missing||['stalled','overdue','blocked','question','recovery'].includes(s.status);
          const choices=node('details',null,'project-gate recovery-options');
          choices.append(node('summary',alert?'Review options':'Change assignment'));
          choices.open=!!(targeted||alert);
          const backups=(s.backups||[]).map(id=>people.find(p=>p.binding.device_id===id)).filter(Boolean);
          if(s.branch?.length){
            const steps=s.branch.map(n=>project.steps[n-1].label).join(' → ');
            const box=node('details',null,'recovery-separate');
            box.open=targeted&&props.review==='separate';
            box.append(node('summary','Separate follow-up'),node('p',steps),
              node('small','Keep task #'+s.task+', its evidence, deadline and approval holds. No new request will be sent.'),
              button('Move to follow-up',()=>decide('project_separate',s,'Move '+steps+' into a separate follow-up? All approval holds stay in place.',{stamp:s.stamp})));
            choices.append(box);
          }
          if(backups.length){
            const best=backups[0],box=node('details',null,'recovery-backup');
            box.open=targeted&&props.review==='backup';
            box.append(node('summary','Review backup'),node('p','Suggested · '+personName(people,best)+' · '+best.load.open+' open, none blocked or overdue.'),
              node('small','The previous request will close. Only your new instructions go to the backup.'));
            const select=field(box,'Backup phone',choose(backups));
            const message=field(box,'New instructions for backup',area());
            select.addEventListener('change',()=>{message.value='';});
            const hours=field(box,'Backup hours',Object.assign(node('input'),{type:'number',min:1,max:672}),s.hours);
            box.append(button('Confirm handoff',()=>{
              const p=find(backups,select);
              if(!select.reportValidity()||!p||!valid(message)||!hours.reportValidity())return;
              void decide('project_backup',s,'Transfer task #'+s.task+' to '+personName(people,p)+' for '+hours.value+' hours?\n'+message.value.trim(),
                {stamp:s.stamp,recipient:p.binding,message:message.value.trim(),hours:Number(hours.value)});
            }));
            choices.append(box);
          }else choices.append(node('small','No other phone with current permission and no blocked or overdue work is available.'));
          item.append(choices);
        }
        if(!s.task&&s.status==='waiting'&&['active','paused'].includes(project.state))editFuture(item,s,people,decide);
        if(!paused&&['ready','attention'].includes(s.status)){
          const gate=node('details',null,'project-gate');
          gate.open=targeted;
          gate.append(node('summary',s.status==='ready'?'Review next step':'Choose a new recipient'));
          const select=field(gate,'Send to',choose(people));
          if(s.recipient)select.value=s.recipient;
          const text=field(gate,'Final instructions',area(),select.value?s.message:'');
          select.addEventListener('change',()=>{text.value='';});
          const send=button('Approve and send',()=>{
            const p=find(people,select);
            if(!select.reportValidity()||!p||!valid(text))return;
            void decide('project_release',s,'Send step '+s.number+' to '+personName(people,p)+'?\n'+text.value.trim()+'\n'+requirements[s.need]+' · '+s.hours+' hours',
              {recipient:p.binding,message:text.value.trim()});
          });
          send.className='project-primary';
          gate.append(send,button('Skip step',()=>decide('project_skip',s,'Skip this step and its direct dependents? Steps waiting for all earlier work may start.')));
          item.append(gate);
        }else if(!s.task&&s.hold&&s.status==='waiting')item.append(node('small','Your approval is required before dispatch.'));
        row.append(item);
      }
      const controls=node('div',null,'request-choices');
      if(total>=2&&!moved)controls.append(button('Reuse project',async()=>{
        try{
          const result=await read('project_copy',{project_id:project.id});
          if(row.isConnected)build({...result.design,action:'template'});
        }catch(error){issue(status,error);}
      }));
      if(project.state==='active'||paused)controls.append(
        button(paused?'Resume project':'Pause project',()=>decide(paused?'project_resume':'project_pause',null,
          paused?'Resume this project and send any eligible next steps?':'Pause future steps? Existing assignments and deadlines stay open.')),
        button('Stop future steps',()=>decide('project_stop',null,'Stop future steps? Current phone assignments stay open.')));
      row.append(controls);
      row.append(status);list.append(row);
    }
    return list;
  }
  window.VP3PhoneProjectsV1=Object.freeze({interpret,compose,render,repair,learn});
})();
