// Loaded on demand inside the private specialist dialog. All dates displayed
// here are local. Only the server chooses dependencies and commits task changes.
export function mountPlanner({body,modal,node,button,row,hint,board,send,returnToReview,openList}){
  const primary=(text,fn)=>button(text,fn,'vp3-d-primary');
  const call=(decision,p=null,extra={},render=null)=>void send({decision,revision:board.revision,
    ...(p?{id:p.id,token:p.token}:{}),...(!['preview','draft','propose'].includes(decision)?{confirmed:true}:{}),...extra},render);
  const ask=(text,fn)=>()=>{if(window.confirm(text))fn();};
  const stamp=t=>new Date(1000*t).toLocaleString(undefined,{month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});
  const local=t=>{const d=new Date(t*1000);return new Date(d.getTime()-60000*d.getTimezoneOffset()).toISOString().slice(0,16);};
  const epoch=input=>Math.floor(new Date(input.value).getTime()/1000);
  const money=n=>'$'+(n/100).toFixed(2);
  const amount=input=>Math.round(100*Number(input.value));
  const warn=text=>node('p',text,'vp3-plan-risk');
  const tag=text=>node('small',text,'vp3-method-label');
  const card=()=>node('section','','vp3-method-card');
  const label=(where,text,control)=>{
    const l=node('label',text,'vp3-plan-field');
    control.setAttribute('aria-label',text);l.append(control);where.append(l);return control;
  };
  const input=(where,text,type='text',value='')=>{
    const el=node('input');el.type=type;el.value=value;
    if(type==='number'){el.min='0';el.max='10000000';el.step='0.01';el.inputMode='decimal';}
    return label(where,text,el);
  };
  const select=(where,text,options,selected)=>{
    const el=node('select');
    for(const [value,name] of Object.entries(options))el.add(new Option(name,value));
    if(selected!==undefined)el.value=selected;
    return label(where,text,el);
  };
  const flag=(where,text)=>{
    const l=node('label','','vp3-plan-flag'),el=node('input');el.type='checkbox';
    l.append(el,document.createTextNode(text));where.append(l);return el;
  };
  const fold=(where,text,opened=false)=>{
    const el=node('details');el.append(node('summary',text));el.open=opened;where.append(el);return el;
  };
  const screen=(caption,detail)=>{
    const root=node('div','','vp3-methods vp3-plans'),head=node('section','','vp3-method-intro');
    head.append(tag('PRIVATE PROJECTS'),node('h3',caption),hint(detail));
    root.append(head);body.replaceChildren(root);modal.scrollTop=0;
    return [root,head];
  };
  function comparison(where,groups){
    const d=fold(where,'Compare past workflows');
    d.append(hint('Same project type, context and custom milestones. Clean finishes met the original deadline and budget with every step accepted on time without revisions. Comparisons are observational.'));
    for(const s of Object.values(groups)){
      d.append(node('h5',s.name));
      d.append(hint(s.starts?s.wins+' clean finishes from '+s.starts+' starts · '+s.finished+' finished · '+s.abandoned+' stopped · '+s.late+' late · '+s.over+' over budget. '+s.changes+' interventions per start.'+
        (s.finished?' Completed projects averaged '+s.minutes+' min and '+money(s.meanCost)+'.':'')+
        (s.veto?' Two recent setbacks.':''):'No matching history yet.'));
    }
  }
  function setup(root,spec={}){
    const c=card(),grid=node('div','','vp3-plan-grid');
    root.append(c);c.append(node('h4','New project'));
    const goal=input(c,'Project goal','text',spec.goal);goal.placeholder='Launch a new store collection';goal.required=true;goal.minLength=4;goal.maxLength=200;
    c.append(grid);
    const due=input(grid,'Deadline','datetime-local',local(spec.due||Date.now()/1000+7*86400));due.required=true;
    const cap=input(grid,'Budget in USD (optional)','number',spec.budget==null?'':(spec.budget/100).toFixed(2));
    const kind=select(grid,'Project type',{auto:'Detect from goal',...board.kinds},spec.kind);
    const releases=board.releases||{};
    const link=Object.keys(releases).length?select(c,'Link a verified release (optional)',{'':'Standalone project',...releases},spec.release_ref):null;
    if(link)link.onchange=()=>{
      if(link.value){kind.value='release';due.value='';}
    };
    const context=select(grid,'Familiarity',{routine:'Routine',unfamiliar:'Unfamiliar'},spec.context);
    const mode=select(c,'Workflow',{auto:'Suggest from history',...board.modes},spec.mode);
    const details=fold(c,'Add custom milestones',!!spec.extra?.length);
    details.append(hint('To suggest an eligible specialist, begin a milestone with its full name and a colon. Review every assignment in the preview.'));
    const labels=Array.from({length:3},(_,i)=>{
      const el=input(details,'Milestone '+(i+1),'text',spec.extra?.[i]);el.maxLength=84;return el;
    });
    c.append(hint('Schedule estimates use elapsed hours. A budget only tracks costs you enter. Approval creates private tasks. Each Chat draft, message or external action needs a separate decision.'));
    const error=warn('');error.hidden=true;error.setAttribute('role','alert');c.append(error);
    c.append(row(primary('Preview plan',()=>{
      for(const el of [goal,due,cap])if(!el.reportValidity())return;
      const extra=labels.map(x=>x.value.trim()).filter(Boolean),seconds=epoch(due);
      if(goal.value.trim().length<4||!(seconds>Date.now()/1000&&seconds<=Date.now()/1000+366*86400)||new Set(extra.map(x=>x.toLowerCase())).size!==extra.length){
        error.hidden=false;error.textContent='Enter a goal of at least four characters, a deadline within a year and distinct milestones.';return;
      }
      const spec={goal:goal.value.trim(),kind:kind.value,extra,due:seconds,budget:cap.value===''?null:amount(cap),mode:mode.value,context:context.value};
      if(link?.value){spec.release_ref=link.value;spec.kind='release';}
      call('preview',null,{spec},v=>preview(v.preview));
    }),button('Cancel',home)));
  }
  function preview(v){
    const spec=v.spec;
    const [root,h]=screen(spec.goal,board.kinds[spec.kind]+' · '+board.modes[v.mode]+' · '+v.steps.length+' tasks');
    h.append(node('strong','Target · '+stamp(spec.due)),hint('Estimated finish · '+stamp(v.finish)+(spec.budget==null?'':' · Budget '+money(spec.budget))),hint((v.requireChoice?'':'Suggested · '+board.modes[v.suggested]+'. ')+v.reason));
    if(v.release)h.append(hint('Verified release · '+v.release+'. Approval creates a separate private project. Nothing is published or booked.'));
    if(v.risk)h.append(warn('The estimated work extends past your deadline.'));
    if(v.costRisk)h.append(warn('Comparable projects averaged more than this budget.'));
    if(!v.ready)h.append(warn(v.requireChoice&&spec.mode==='auto'?'Edit the plan and select a workflow.':'One or more specialists are unavailable. Check their access and trials.'));
    h.append(row(button('Edit plan',()=>setup(screen('Edit project','Review each change before approving.')[0],spec)),button('Cancel',home)));
    comparison(root,v.comparison);
    const controls=[];
    const approve=primary('Approve plan',ask('Create a private list and '+v.steps.length+' tasks for this plan?',()=>call('approve',null,{spec,token:v.token})));
    approve.disabled=!v.ready;
    const update=primary('Update preview',()=>call('preview',null,{spec:{...spec,roles:controls.map(o=>o?.value||'')}},r=>preview(r.preview)));
    update.hidden=true;
    v.steps.forEach((s,i)=>{
      const c=card();root.append(c);
      c.append(tag('STEP '+(i+1)+' · '+s.hours+' h'),node('h4',s.label),hint(stamp(s.due)+' · '+(s.wait.length?'After '+s.wait.map(k=>k+1).join(', '):'Start here')));
      if(s.setbacks>=2)c.append(warn('Time allowance increased after '+s.setbacks+' setbacks.'));
      if(!s.options.length){c.append(warn(s.why));controls.push(null);return;}
      const choice=select(c,'Specialist for step '+(i+1),Object.fromEntries(s.options.map(o=>[o.kind,o.name])),s.role);
      const why=hint(s.why);c.append(why);controls.push(choice);
      choice.onchange=()=>{
        why.textContent=s.options.find(o=>o.kind===choice.value).why;
        approve.disabled=true;approve.hidden=true;update.hidden=false;
      };
    });
    root.append(row(approve,update,button('Cancel',home)));
  }
  function recovery(p,proposal,due){
    const [root,h]=screen('Review changes',p.goal);
    h.append(node('strong',board.modes[proposal.mode]),hint('New target · '+stamp(proposal.due)+' · Estimated finish · '+stamp(proposal.finish)));
    if(proposal.risk)h.append(warn('The updated plan is still forecast to miss the target.'));
    if(!proposal.changes.length)h.append(hint('The current schedule already fits these settings. Check unresolved blockers in your plan.'));
    for(const change of proposal.changes)h.append(node('p',change));
    h.append(row(button('Keep current plan',home)));
    proposal.plan.forEach((s,i)=>{
      const old=p.steps[i];if(old.done||old.due===s.due&&old.name===s.name)return;
      const c=card();c.append(node('h4',(i+1)+'. '+old.label),hint(old.name+' · '+stamp(old.due)),node('strong',s.name+' · '+stamp(s.due)));root.append(c);
    });
    if(proposal.changes.length)root.append(row(primary('Apply changes',()=>call('apply',p,{due,proposal:proposal.token})),button('Cancel',home)));
  }
  function step(where,p,s,i){
    const states={ready:'Ready',accepted:'Accepted',review:'Review result',waiting:'Waiting',blocked:'Blocked',cancelled:'Cancelled',
      waiting_task:'Waiting in Tasks',missing:'Check task',access:'Check access'};
    const d=fold(where,(i+1)+'. '+s.label+' · '+states[s.state],!p.paused&&p.next[0]===i);
    d.dataset.step=i;
    d.append(node('strong',s.name),hint('Target · '+stamp(s.due)+' · '+s.hours+' h'+(s.wait.length?' · After '+s.wait.map(k=>k+1).join(', '):'')));
    if(s.done&&s.outcome==='unverified'){
      d.append(warn('Previous acceptance is on hold. Verify this task and all prerequisites.'));
      if(s.can_reconfirm){
        const used=flag(d,'I used the specialist’s advice for this revised result');
        d.append(row(primary('Confirm revised result',ask('Confirm this completed task again and keep the previously recorded cost?',()=>call('reconfirm',p,{step:i,used:used.checked})))));
      }
      return;
    }
    if(s.done){d.append(hint('Accepted '+stamp(s.done)+' · '+money(s.cost)+(s.revised?' · Revised':'')));return;}
    if(p.paused||p.status==='suspended')return;
    if(s.state==='blocked')d.append(warn(board.blocks[s.issue]),row(button('Resolve blocker',()=>call('resolve',p,{step:i}))));
    if(s.state==='cancelled')d.append(row(button('Replace task',ask('Create a new task and leave the cancelled one intact?',()=>call('replace',p,{step:i})))));
    if(!['ready','review'].includes(s.state))return;
    if(s.state==='ready'){
      d.append(row(primary('Prepare Chat draft',()=>call('draft',p,{step:i}))),hint('Review and send it yourself in Chat.'));
      const block=fold(d,'Flag a blocker'),reason=select(block,'Reason',board.blocks);
      block.append(row(button('Flag blocker',()=>call('block',p,{step:i,reason:reason.value}))));
    }else d.append(hint('This task was completed in Tasks & Lists. Review it before advancing.'));
    const record=fold(d,'Record result',s.state==='review'),cost=input(record,'Actual cost in USD','number','0');
    cost.required=true;
    const used=flag(record,'I used this specialist’s advice'),revised=flag(record,'I had to revise the result');
    record.append(row(primary('Accept result',()=>{
      if(!cost.reportValidity())return;
      if(window.confirm('Accept step '+(i+1)+', mark its task complete and record '+money(amount(cost))+'? No payment will be made.')){
        call('accept',p,{step:i,cost:amount(cost),revised:revised.checked,used:used.checked});
      }
    })));
  }
  function project(root,p){
    const c=card();root.append(c);
    c.append(tag(board.kinds[p.kind]+' · '+(p.paused?'Paused':board.modes[p.mode])),node('h4',p.goal));
    const progress=node('progress');progress.max=p.total;progress.value=p.accepted;progress.setAttribute('aria-label','Accepted steps');
    c.append(progress,node('strong',p.accepted+' of '+p.total+' accepted'),hint('Target · '+stamp(p.due)+'\nEstimated finish · '+stamp(p.finish)+'\n'+money(p.spent)+' recorded'+(p.budget===null?'':' of '+money(p.budget))));
    if(p.risks.length){
      c.append(warn(p.risks[0]));
      if(p.risks.length>1){
        const rest=fold(c,'More risks ('+(p.risks.length-1)+')');
        p.risks.slice(1).forEach(text=>rest.append(hint(text)));
      }
    }
    const actions=row(button('Open task list',()=>openList(p.list)),button(p.paused?'Resume project':'Pause project',()=>call(p.paused?'resume':'pause',p)));
    if(!p.evidence_missing&&p.undo&&!p.paused&&p.status!=='suspended')actions.append(button('Undo replan',()=>call('undo',p)));
    c.append(actions);
    if(!p.evidence_missing&&!p.paused&&p.status!=='suspended'){
      const r=fold(c,'Replan unfinished work');
      const due=input(r,'New deadline (optional)','datetime-local');
      r.append(hint('Keep the original date by leaving this blank. Completed steps stay in place. You can undo a replan until the next change to a step.'),
        row(button('Review changes',()=>{
          if(!due.reportValidity())return;
          const value=due.value?epoch(due):null;
          call('propose',p,{due:value},b=>recovery(p,b.proposal,value));
        })));
    }
    c.append(node('h5','Project steps'));
    p.steps.forEach((s,i)=>step(c,p,s,i));
    comparison(c,p.comparison);
    const stop=fold(c,'End project early');
    stop.append(hint('This keeps the original tasks and records a stopped project.'),
      row(button('End project',ask('End this project and keep its task list?',()=>call('abandon',p)))));
  }
  function home(){
    const [root,h]=screen('Project workspace','Preview a goal, choose specialists and approve each result. Your project history stays in this Agent.');
    const controls=row();
    if(board.projects.length<3)controls.append(primary('New project',()=>setup(screen('Plan a project','Preview before creating tasks.')[0])));
    else h.append(hint('Three plans are open. Finish or end one before starting another.'));
    controls.append(button('Refresh projects',()=>void send()),button('Improvements',returnToReview));h.append(controls);
    for(const p of board.projects)project(root,p);
    if(board.history.length||board.missing){
      const past=card();root.append(past);
      past.append(node('h4','Project history'),hint('Up to 18 finished or stopped projects. Times and costs reflect your recorded results. Original deadlines and workflows still count after replanning.'));
      if(board.missing)past.append(warn(board.missing+' excluded because task evidence changed. Review the original tasks.'));
      for(const item of board.history){
        const d=fold(past,board.kinds[item.kind]+' · '+(item.closed?'Completed':'Stopped')+' · '+money(item.cost));
        d.append(hint(board.modes[item.mode]+' · '+Math.ceil(item.seconds/60)+' min · '+item.firstPass+'/'+item.total+' on time without revision · '+item.changes+' interventions'+
          (item.late?' · Late':'')+(item.over?' · Over budget':'')));
      }
      past.append(row(button('Forget project history',ask('Clear project learning history? Open plans and task lists will stay.',()=>call('forget')))));
    }
  }
  home();
}
