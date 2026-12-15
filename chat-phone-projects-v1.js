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
  const statuses={waiting:'Waiting for earlier work',assigned:'Assigned',ready:'Your approval needed',attention:'Choose a phone',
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
  function interpret(line){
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

  function compose(box,people,draft,submit){
    box.className='project-editor';
    if(!people.length){box.append(node('p','Connect a phone with request permission before starting a project.'));return;}
    const form=node('form'),entries=node('div',null,'project-steps'),review=node('section',null,'project-review');
    const status=node('p');status.setAttribute('role','status');
    box.append(node('h3','New project'),form,review,status);
    if(draft.original)form.append(node('p',draft.original));
    form.append(node('small','The title and step names stay private. Each phone receives its own instructions, requirements and deadline.'));
    const title=field(form,'Project title',input(160),draft.title||'');
    form.append(entries);
    const rows=[];
    const add=button('Add step',()=>append({}));
    const remove=button('Remove last step',()=>{rows.pop().box.remove();buttons();});
    const buttons=()=>{add.disabled=rows.length>=8;remove.disabled=rows.length<=2;};
    function append(data){
      const n=rows.length+1,box=node('fieldset');
      box.append(node('legend','Step '+n));
      const label=field(box,'Step name',input(90),data.label||'');
      const person=field(box,'Assigned phone',choose(people,data.who));
      if(data.who&&!person.value)box.append(node('small','Choose the intended phone for “'+data.who+'”.'));
      const message=field(box,'Instructions to send',area(),data.message||'');
      const need=field(box,'Required response',options(Object.entries(requirements)),data.need||'answer');
      const rules=[['0','At project start']];
      if(n>2)rules.push(['-1','After all prior steps finish']);
      for(let i=1;i<n;i++)rules.push([String(i),'After step '+i+' is approved']);
      const after=field(box,'Start',options(rules),String(data.after??(n-1)));
      const when=field(box,'Which answer',options([['always','Either answer'],['yes','Yes only'],['no','No only']]));
      const hours=field(box,'Hours to finish',Object.assign(node('input'),{type:'number',min:'1',max:'672'}),'24');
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
      const payload={steps,title:title.value.trim(),timezone:Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC',project_id:crypto.randomUUID().replaceAll('-','')};
      review.replaceChildren(node('h3',payload.title),node('p','Starting confirms these instructions. Later steps wait for the required approvals. No replies or files are forwarded.'));
      steps.forEach((s,i)=>{
        const row=node('article');
        row.append(node('strong',(i+1)+' · '+s.label),node('span',personName(people,find(people,rows[i].person))+' · '+requirements[s.need]+' · '+s.hours+'h'),
          node('small',startLabel(s)+(s.hold?' · Ask again before sending':'')),node('p',s.message));review.append(row);
      });
      const edit=button('Edit steps',()=>{form.hidden=false;review.hidden=true;status.textContent='';title.focus();});
      const confirm=button('Start project',async()=>{
        if(confirm.disabled)return;
        edit.disabled=confirm.disabled=true;
        try{await submit('project_start',payload);}
        catch(e){issue(status,e);}finally{edit.disabled=confirm.disabled=false;}
      });
      confirm.className='project-primary';
      review.append(edit,confirm);form.hidden=true;review.hidden=false;
      box.scrollIntoView({block:'start'});
    });
  }


  function render({projects,people,focus,open,detail,submit}){
    const list=node('section',null,'project-list');
    if(!projects.length)return list;
    list.append(node('h3','Projects'));
    for(const project of projects){
      const row=node('details',null,'project-card');
      row.dataset.project=project.id;
      const title=node('summary'),heading=node('span');
      const total=project.steps.length,done=project.approved+project.skipped;
      const state=project.state==='complete'?'Complete':project.state==='stopped'?'Stopped':project.attention?project.attention+(project.attention===1?' needs review':' need review'):'In progress';
      heading.append(node('strong',project.title),node('small',project.approved+' of '+total+' approved'+(project.skipped?' · '+project.skipped+' skipped':'')));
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
      for(const s of project.steps){
        const item=node('article');
        const label=s.status==='waiting'&&s.task?'Awaiting acceptance':statuses[s.status]||s.status;
        const name=s.phone?.phone||people.find(p=>p.binding.device_id===s.recipient)?.name;
        item.append(node('strong',s.number+' · '+s.label),node('span',label+(name?' · '+name:'')),
          node('small',requirements[s.need]+' · '+s.hours+'h'+(s.task?' · Task #'+s.task:' · '+startLabel(s))));
        if(s.reply)item.append(node('p',s.reply));
        if(s.advice)item.append(node('small',s.advice));
        if(s.phone)item.append(button(s.status==='review'?'Review submission':s.status==='approved'?'View submission':'Open task',()=>detail({task:s.task},s.phone)));
        if(['ready','attention'].includes(s.status)){
          const gate=node('details',null,'project-gate');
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
      if(project.state==='active')row.append(button('Stop future steps',()=>decide('project_stop',null,'Stop future steps? Current phone assignments stay open.')));
      row.append(status);list.append(row);
    }
    return list;
  }
  window.VP3PhoneProjectsV1=Object.freeze({interpret,compose,render,repair});
})();
