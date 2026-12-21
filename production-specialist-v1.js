(() => {
  'use strict';
  if(window.VP3ProductionSpecialistV1)return;
  const cfg=()=>window.VP3_PRODUCTION_EMAIL_V1;
  const el=(tag,text='')=>{const n=document.createElement(tag);if(text)n.textContent=text;return n;};
  const nonce=()=>crypto.randomUUID().replaceAll('-','');
  const button=(label,fn)=>{const b=el('button',label);b.type='button';b.onclick=e=>{if(e.isTrusted)void fn();};return b;};
  const actions=(...children)=>{const row=el('div');row.className='production-actions';row.append(...children);return row;};
  const field=(parent,label,input)=>{const l=el('label',label);input.setAttribute('aria-label',label);l.append(input);parent.append(l);return input;};
  const select=(parent,label,options)=>{const s=field(parent,label,el('select'));for(const [v,t] of options)s.add(new Option(t,String(v)));return s;};
  const days=Array.from({length:30},(_,i)=>[i+1,String(i+1)]);
  const clock=()=>Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
  const localDate=d=>new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,16);
  const label=s=>String(s||'').replaceAll('_',' ');
  const cutStatus=c=>c.deliveries?c.deliveries+(c.deliveries===1?' delivery recorded':' deliveries recorded'):label(c.state);
  const editorial={ready:'Ready',needs_review:'Needs review',not_reviewed:'Not reviewed'};
  const shotSummary=p=>p.required?p.completed+' / '+p.required+' required captures approved'+(p.unassigned?' · '+p.unassigned+' unassigned':''):'No captures requested';
  async function api(action,fields,signal,capture=false){
    const c=cfg();if(!c?.csrf||!c.binding)throw Error('Refresh this page to open the Production Specialist.');
    const url=new URL(capture?c.captureEndpoint:c.endpoint,location.href);
    if(url.origin!==location.origin)throw Error('Production endpoint unavailable.');
    const controller=new AbortController(),abort=()=>controller.abort();
    const timeout=setTimeout(abort,25000);if(signal?.aborted)abort();else signal?.addEventListener('abort',abort,{once:true});
    try{
    const r=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Working-Attention':c.binding},
      body:JSON.stringify({action,csrf_token:c.csrf,...fields})});
    const data=await r.json();if(!r.ok||data.ok!==true)throw Object.assign(Error(data.error||'Could not verify this production.'),{status:r.status});
    return data;
    }finally{clearTimeout(timeout);signal?.removeEventListener('abort',abort);}
  }
  function receipts(pid,id,current){
    const panel=el('details'),list=el('ol'),status=el('p');panel.append(el('summary','Delivery history'),list,status);
    let after='',loading=false,loaded=false;
    async function load(){
      if(loading||!current()||!panel.isConnected)return;
      loading=true;status.replaceChildren();
      try{
        const d=await api('delivery_history',{production_id:pid,id,...(after?{after}:{})});
        if(!current()||!panel.isConnected)return;
        for(const r of d.items){
          const row=el('li',r.destination+' · '+new Date(Number(r.delivered_epoch)*1000).toLocaleString()+' · Recorded by '+(r.actor||'Production owner'));
          if(r.receipt_url){const u=new URL(r.receipt_url);if(['http:','https:'].includes(u.protocol)){const a=el('a','Receipt');a.href=u.href;a.target='_blank';a.rel='noopener noreferrer';row.append(' · ',a);}}
          list.append(row);
        }
        after=d.next;loaded=true;
        if(after)status.append(button('Earlier deliveries',load));else if(!list.childElementCount)status.textContent='No deliveries recorded for this cut.';
      }catch(e){if(current()){list.replaceChildren();loaded=false;after='';status.textContent=e.message;}}
      finally{loading=false;}
    }
    panel.ontoggle=()=>{if(panel.open&&!loaded)void load();};return panel;
  }
  function mount({host,productionId='',initialStory='',initialView='shots',chatScope=null,current=()=>true,onChange=()=>{}}){
    const config=cfg(),root=el('section'),nav=el('div'),body=el('div'),status=el('p');
    root.className='vp3-production-specialist';root.setAttribute('aria-label','Production specialist workspace');
    status.setAttribute('role','status');root.append(nav,status,body);host.replaceChildren(root);
    let pid=productionId,serial=0,dead=false,active=null,nested=null,voice=null,writing=false;
    const intentions=new Map();
    const live=()=>!dead&&current()&&root.isConnected&&cfg()===config&&!window.VP3ParticipantContinuity?.selectedContext?.()
      &&(!window.STONEFELLOW_CHAT?.userId||String(window.STONEFELLOW_CHAT.userId)===config.ownerKey)
      &&(!window.STONEFELLOW_CHAT?.workingAttentionBinding||window.STONEFELLOW_CHAT.workingAttentionBinding===config.binding);
    const valid=t=>live()&&serial===t;
    const tell=s=>{if(live())status.textContent=s;};
    function reset(){
      ++serial;active?.abort();active=new AbortController();nested?.dispose();nested=null;voice?.cancel();voice=null;
      body.replaceChildren();status.textContent='';return serial;
    }
    function report(e,t){
      if(!valid(t))return;
      if([401,403,404,419].includes(e.status)){reset();body.replaceChildren();}
      tell(e.name==='AbortError'||e.name==='TimeoutError'?'The response timed out. Retry to confirm the saved result.':e.message);
    }
    const picker=select(nav,'Production',[['','All my productions']]);
    const known=new Set();let listAfter='';
    async function options(){
      const t=serial;
      try{
        const d=await api('list',listAfter?{after:listAfter}:{});
        if(!live())return;
        for(const p of d.productions)addOption(p);
        listAfter=d.next;moreOptions.hidden=!listAfter;picker.value=pid;
      }catch(e){report(e,t);}
    }
    function addOption(p){if(!known.has(p.id)){known.add(p.id);picker.add(new Option(p.title,p.id));}}
    const moreOptions=button('More productions',options);moreOptions.hidden=true;
    nav.append(actions(moreOptions,button('Refresh briefing',()=>briefing())));
    picker.onchange=()=>{if(!writing){pid=picker.value;void briefing();}};
    function back(){return button('Back to briefing',()=>briefing());}
    function start(name){const t=reset();body.append(back(),el('h3',name));return t;}
    function dictation(input,t){
      return button('Dictate '+(input.getAttribute('aria-label')||'text').toLowerCase(),()=>{
        voice?.cancel();if(!window.VP3TaskDictationV1){tell('Voice input is unavailable. Type in this field.');input.focus();return;}
        voice=window.VP3TaskDictationV1.capture({current:()=>valid(t),onStatus:tell,onText:(value,final)=>{if(final&&valid(t)){input.value=value.slice(0,input.maxLength);input.focus();}}});
      });
    }
    async function write(t,action,fields,success,capture=false){
      if(!valid(t)||writing)return false;
      const key=JSON.stringify([action,fields]);if(!intentions.has(key))intentions.set(key,nonce());
      writing=true;root.inert=true;
      try{
        const result=await api(action,{...fields,operation_id:intentions.get(key)},active.signal,capture);
        if(!valid(t))return false;
        intentions.delete(key);onChange();tell(success);return result;
      }catch(e){report(e,t);return false;}
      finally{writing=false;root.inert=false;}
    }
    function taskForm(b,existing=null){
      const t=start(existing?'Edit production task':'+ Production Task'),form=el('form'),id=existing?.id||nonce(),v=existing?.source.task;
      const title=field(form,'Task title',el('input'));title.required=true;title.maxLength=190;title.setAttribute('aria-label','Task title');
      form.append(dictation(title,t));
      const note=field(form,'Instructions',el('textarea'));note.maxLength=2000;note.setAttribute('aria-label','Instructions');form.append(dictation(note,t));
      const story=select(form,'Story',[['','Production level'],...b.stories.map(s=>[s.id,s.title])]);
      const member=select(form,'Assign to',[['0','Unassigned'],...b.members.map(m=>[m.id,m.name])]);
      const priority=select(form,'Priority (10 is urgent)',Array.from({length:10},(_,i)=>[i+1,i===9?'10 — Urgent':String(i+1)]));priority.value='5';
      const due=field(form,'Due date and time',el('input'));due.type='datetime-local';
      const reminder=field(form,'Reminder date and time',el('input'));reminder.type='datetime-local';
      const quick=select(form,'Remind in days',days);
      form.append(button('Remind in selected days',()=>{const d=new Date();d.setDate(d.getDate()+Number(quick.value));reminder.value=localDate(d);}));
      const repeat=select(form,'Recurring reminder',[[0,'Once'],...days.map(([v])=>[v,v===1?'Daily':'Every '+v+' days'])]);
      if(existing){
        title.value=existing.title;note.value=existing.note;story.value=v.story_id||'';story.disabled=true;
        member.value=String(v.assignee_id||0);priority.value=String(v.priority);
        if(v.due_epoch)due.value=localDate(new Date(v.due_epoch*1000));
        if(v.reminder_epoch)reminder.value=localDate(new Date(v.reminder_epoch*1000));
        repeat.value=String(v.repeat_days||0);
      }
      const submit=el('button',existing?'Save production task':'Create production task');submit.type='submit';form.append(el('small','Times use '+clock()+'.'),submit);
      form.onsubmit=async e=>{
        e.preventDefault();if(!e.isTrusted||!form.reportValidity())return;
        const saved=await write(t,existing?'task_edit':'task_create',{production_id:b.id,id,...(existing?{expected_revision:existing.revision}:{story_id:story.value||null}),title:title.value.trim(),note:note.value.trim(),
          assignee_id:Number(member.value),due_local:due.value,reminder_local:reminder.value,timezone:clock(),priority:Number(priority.value),repeat_days:Number(repeat.value)},'Production task created.');
        if(saved)await briefing(existing?'Production task updated.':'Production task created.');
      };
      body.append(form);title.focus();
    }
    async function taskPanel(b,task){
      const t=start(task.title);
      try{
        const d=await api('node_read',{production_id:b.id,id:task.id},active.signal);
        if(!valid(t))return;
        const n=d.node,v=n.source.task;if(!v)throw Error('This task is unavailable.');
        body.append(el('p',n.note),el('p',label(v.progress)+' · '+(v.assignee_name||'Unassigned')+' · Priority '+v.priority+'/10'));
        const save=async(a,f,m)=>{if(await write(t,a,{production_id:b.id,id:n.id,expected_revision:n.revision,...f},m))await taskPanel(b,task);};
        if(b.can_manage&&n.can_edit&&!v.completed)body.append(button('Edit production task',()=>taskForm(b,n)));
        if(v.can_update)body.append(button(v.completed?'Reopen task':'Mark complete',()=>save('task_status',{completed:!v.completed},'Task updated.')));
        const q=window.VP3ProductionTaskQueueV1;
        if(v.video_revision&&q)body.append(q.revisionPanel({...v,id:n.id,production_id:b.id},{current:()=>valid(t),save}));
        if(v.can_progress&&q)body.append(q.progressForm(v,f=>save('task_progress',f,'Progress saved.')));
        if(v.can_view_history&&q)body.append(q.taskHistory({production_id:b.id,id:n.id},{expanded:true,current:()=>valid(t),
          resume:revision=>save('task_progress',{expected_revision:revision,progress:'in_progress',note:''},'Task resumed.')}));
      }catch(e){report(e,t);}
    }
    function cutPanel(b,c){
      const t=start(c.title+' · Cut v'+c.version);
      if(c.can_review){
        const inbox=el('div');body.append(inbox);
        nested=window.VP3ProductionReviewInboxV1.mount({host:inbox,productionId:b.id,deliveryId:c.id,current:()=>valid(t),
          initialFilter:c.state==='approved'?'ready':c.state==='changes_requested'?'revisions':'pending',onChange});
      }else{
        void api('node_read',{production_id:b.id,id:c.id},active.signal).then(({node})=>{
          if(!valid(t))return;body.append(el('p',label(node.video_delivery.state)));
          if(node.source.preview_url){const video=el('video');video.controls=true;video.preload='none';video.src=node.source.preview_url;body.append(video);}
          if(b.role==='owner')body.append(receipts(b.id,c.id,()=>valid(t)));
        }).catch(e=>report(e,t));
      }
    }
    async function storyPanel(b,s){
      const t=start(s.title);
      try{
        const d=await api('node_read',{production_id:b.id,id:s.id},active.signal);if(!valid(t))return;
        const r=d.node.readiness;body.append(el('p','Editorial review · '+editorial[r.state]),el('p',shotSummary(d.node.source.progress)),el('p',s.open+' open team tasks · '+s.blocked+' blocked'));
        if(r.review_token&&r.state!=='ready')body.append(button('Mark editorial review ready',async()=>{
          if(await write(t,'story_mark_ready',{production_id:b.id,id:s.id,expected_revision:d.node.revision,review_token:r.review_token},'Editorial review recorded.'))await briefing('Editorial review recorded.');
        }));
        for(const task of b.tasks.filter(x=>x.story_id===s.id))body.append(button(task.title,()=>taskPanel(b,task)));
        for(const c of s.cuts)body.append(button('Open '+c.title+' · v'+c.version,()=>cutPanel(b,c)));
        if(b.role==='owner')body.append(button('Shot list',()=>shotPlan(b,s)));
        if(b.can_manage)body.append(button('Draft rough cut from this story',()=>storyRoughCut(b,s)));
      }catch(e){report(e,t);}
    }
    function matchButton(b,storyId,shot,t){
      return button('Match this shot',()=>{
        const scope={production_id:b.id,story_id:storyId,task_id:shot.id};
        window.VP3ShotMatch.open({
          title:shot.title, editable:b.can_manage, signal:active.signal,
          read:()=>api('shot_match_read',scope,active.signal,true),
          pickup:(action,fields,signal)=>api(action,{...scope,...fields},signal,true),
          save:fields=>api('shot_match_save',{...scope,...fields},active.signal,true),
          current:()=>valid(t)
        });
      });
    }
    async function capturePanel(b,task,story=null){
      const t=start(task.title);
      if(story)body.append(button('Back to shot list',()=>shotPlan(b,story)));
      try{
        const d=await api('detail',{id:b.id},active.signal,true);if(!valid(t))return;
        const c=d.tasks.find(x=>x.id===task.id);if(!c)throw Error('Capture assignment unavailable.');
        body.append(el('p',c.instructions),el('p',label(c.state)+' · '+c.phone_name));
        if(c.state==='completed'&&c.story_id&&b.role==='owner')body.append(matchButton(b,c.story_id,c,t));
        if(c.review){const u=new URL('chat.php',new URL(config.deskUrl,location.href));u.searchParams.set('agent',c.review.agent_id||'system');u.searchParams.set('conversation_id',c.review.conversation_id);u.searchParams.set('message_id',c.review.message_id);
          const link=el('a','Review submitted take');link.href=u;body.append(link);}
        if(b.can_manage&&c.available&&!['draft','cancelled','completed'].includes(c.state)){
          const note=field(body,'Reply to phone',el('textarea'));note.maxLength=1000;note.setAttribute('aria-label','Reply to phone');body.append(dictation(note,t),button('Send reply',async()=>{
            if(await write(t,'task_reply',{id:c.id,expected_revision:c.revision,note:note.value.trim()},'Reply sent.',true))await briefing('Reply sent.');
          }));
        }
      }catch(e){report(e,t);}
    }
    async function shotPlan(b,story){
      const t=start('Shot list · '+story.title),scope={production_id:b.id,story_id:story.native_id};
      const list=el('div'),controls=el('div'),summary=el('p');
      const fields=r=>({id:r.id,title:r.title.trim(),instructions:r.instructions.trim(),media_type:r.media_type,device_id:r.device_id||null});
      let rows=[],phones=[],token='',saved=false,baseline='';
      const editable=b.can_manage;
      const states={planned:'Not sent',draft:'Not sent',assigned:'Awaiting footage',accepted:'Accepted by phone',submitted:'Awaiting review',
        completed:'Approved',retake_requested:'Retake requested',retake_expired:'Retake expired',declined:'Declined',cancelled:'Cancelled',type_mismatch:'Wrong media type',media_unavailable:'Media unavailable'};
      function add(title='',instructions='',selected=false){
        rows.push({id:nonce(),title,instructions,media_type:'video',device_id:null,state:'planned',selected});
      }
      function fromBrief(){
        const present=new Set(rows.flatMap(r=>[r.title,r.instructions]));
        for(const line of (story.brief||'').split(/\n+|(?<=[.!?])\s+/u).map(x=>x.replace(/^[•*\-\s]+/u,'').trim()).filter(Boolean)){
          if(!present.has(line)&&rows.length<100){add(line.slice(0,190),line,true);present.add(line);}
        }
      }
      function loadState(result){
        saved=result.saved;token=result.token;rows=result.shots.map(r=>({...r,selected:false}));
        baseline=JSON.stringify(rows.map(fields));
      }
      function render(){
        list.replaceChildren();const count=rows.filter(r=>r.state==='completed').length;
        summary.textContent=rows.length?rows.length+' shots · '+count+' approved':'No shots planned yet.';
        rows.forEach((r,index)=>{
          const row=el('fieldset'),legend=el('legend','Shot '+(index+1)+' · '+(states[r.state]||label(r.state)));row.append(legend);
          if(editable&&!r.sent){
            const pick=field(row,'Send this shot',el('input'));pick.type='checkbox';pick.checked=!!r.selected;
            pick.onchange=()=>{r.selected=pick.checked;};
          }
          if(editable&&!r.native){
            const title=field(row,'Shot title',el('input'));title.maxLength=190;title.value=r.title;title.oninput=()=>{r.title=title.value;};
            const note=field(row,'Shot instructions',el('textarea'));note.maxLength=2000;note.value=r.instructions;note.oninput=()=>{r.instructions=note.value;};
            const type=select(row,'Media type',[['video','Video'],['photo','Photo']]);type.value=r.media_type;type.onchange=()=>{r.media_type=type.value;};
          }else row.append(el('strong',r.title),el('p',r.instructions),el('p',label(r.media_type)));
          if(editable&&!r.sent){
            const options=[['','Choose a phone'],...phones.map(p=>[p.id,p.name])];
            if(r.device_id&&!phones.some(p=>p.id===r.device_id))options.push([r.device_id,'Previously selected phone · unavailable']);
            const phone=select(row,'Connected phone',options);phone.value=r.device_id||'';phone.onchange=()=>{r.device_id=phone.value||null;};
          }else if(r.phone_name)row.append(el('p',r.phone_name+(r.sent&&!r.available&&['assigned','accepted','retake_requested'].includes(r.state)?' · Phone unavailable':'')));
          if(r.state==='completed')row.append(matchButton(b,story.native_id,r,t));
          if(r.sent)row.append(button('Open capture',()=>capturePanel(b,r,story)));
          if(editable){
            const move=offset=>{rows.splice(index,1);rows.splice(index+offset,0,r);render();list.children[index+offset].querySelector('button')?.focus();};
            const up=button('Move up',()=>move(-1)),down=button('Move down',()=>move(1));up.disabled=index===0;down.disabled=index===rows.length-1;
            const order=actions(up,down);
            if(!r.native)order.append(button('Remove shot',()=>{rows.splice(index,1);render();}));
            row.append(order);
          }
          list.append(row);
        });
      }
      async function persist(){
        const shots=rows.map(fields);
        if(shots.some(r=>!r.title)){tell('Enter a title for each shot before saving.');return false;}
        if(saved&&JSON.stringify(shots)===baseline)return true;
        const result=await write(t,'shot_list_save',{...scope,token,shots},'Shot list saved.',true);
        if(!result)return false;
        const selected=new Set(rows.filter(r=>r.selected).map(r=>r.id));
        loadState(result);
        for(const r of rows)r.selected=selected.has(r.id)&&!r.sent;
        render();
        if(baseline!==JSON.stringify(shots)){tell('The saved list has since changed. Review it before sending.');return false;}
        return true;
      }
      async function send(){
        const targets=rows.filter(r=>r.selected&&!r.sent);
        if(!targets.length){tell('Select at least one unsent shot.');return;}
        if(targets.some(r=>!r.device_id)){tell('Choose a connected phone for each selected shot.');return;}
        if(!await persist()||!valid(t))return;
        const ids=targets.map(r=>r.id);
        const result=await write(t,'shot_list_send',{...scope,token,ids},ids.length+' capture request(s) sent.',true);
        if(result){loadState(result);render();}
      }
      try{
        const [result,choices]=await Promise.all([api('shot_list_read',scope,active.signal,true),editable?api('choices',{},active.signal,true):{phones:[]}]);
        if(!valid(t))return;
        phones=choices.phones.filter(p=>p.ready);loadState(result);
        if(!saved&&!rows.length&&editable)fromBrief();
        body.append(summary,list,controls);
        if(editable){
          controls.append(actions(button('Add shot',()=>{if(rows.length>=100){tell('A story can have up to 100 shots.');return;}add();render();list.lastElementChild?.querySelector('input[aria-label="Shot title"]')?.focus();}),
            button('Add from brief',()=>{fromBrief();render();}),button('Save shot list',persist),button('Send selected capture requests',send)));
        }
        controls.append(button('Reload saved list',()=>shotPlan(b,story)));
        if(editable)controls.append(button('Draft rough cut from this story',async()=>{
          if(await persist()&&valid(t))storyRoughCut(b,story);
        }));
        render();
      }catch(e){report(e,t);}
    }
    function storyRoughCut(b,story){
      const t=start('Draft rough cut · '+story.title),host=el('div');
      body.append(button('Back to shot list',()=>shotPlan(b,story)),host);
      nested=window.VP3VideoRoughCutV1?.mount({host,scope:{...chatScope,binding:config.binding},csrf:config.csrf,current:()=>valid(t),
        story:{production_id:b.id,story_id:story.native_id,title:story.title}});
      if(!nested)tell('Reload this page to open the Video Specialist rough-cut editor.');
    }
    function shotForm(b,story=null,manual=false){
      const t=start(manual?'Request capture':'Draft shot list from brief'),form=el('form');
      const source=select(form,'Source brief',[['','Production brief'],...b.capture_stories.map(s=>[s.id,s.title])]);source.value=story?.id||'';source.disabled=true;
      const drafts=el('div'),submit=el('button','Send selected capture requests');submit.type='submit';
      let rows=[],phones=[];submit.disabled=true;
      function draft(){
        const s=b.capture_stories.find(x=>x.id===source.value),brief=(s?s.brief:b.brief)||'';
        const lines=manual?['']:Array.from(new Set(brief.split(/\n+|(?<=[.!?])\s+/u).map(x=>x.replace(/^[•*\-\s]+/u,'').trim()).filter(Boolean)));
        rows=[];drafts.replaceChildren();
        if(!lines.length){drafts.append(el('p','Save a production or story brief to draft shots.'));submit.disabled=true;return;}
        for(const line of lines){
          const row=el('fieldset'),pick=field(row,'Send this shot',el('input'));pick.type='checkbox';pick.checked=true;
          const title=field(row,'Shot title',el('input'));title.maxLength=190;title.value=line.slice(0,190);
          const note=field(row,'Shot instructions',el('textarea'));note.maxLength=2000;note.value=line;
          const type=select(row,'Media type',[['video','Video'],['photo','Photo']]);
          const phone=select(row,'Connected phone',[['','Choose a phone'],...phones.map(p=>[p.id,p.name])]);
          const msg=el('p');row.append(msg);drafts.append(row);rows.push({id:nonce(),row,pick,title,note,type,phone,msg,sent:false});
        }
        submit.disabled=!phones.length;
      }
      form.append(drafts,submit);body.append(form);
      void api('choices',{},active.signal,true).then(d=>{
        if(!valid(t))return;phones=d.phones.filter(x=>x.ready);source.disabled=false;draft();if(!phones.length)tell('Enable Editor uploads on a connected phone to send a capture request.');
      }).catch(e=>report(e,t));
      source.onchange=()=>{
        const selected=b.capture_stories.find(s=>s.id===source.value);
        if(!manual&&selected){void shotPlan(b,selected);return;}
        draft();
      };
      form.onsubmit=async e=>{
        e.preventDefault();if(!e.isTrusted||writing||!valid(t))return;
        const selected=rows.filter(r=>r.pick.checked&&!r.sent);
        if(!selected.length){tell('Select at least one unsent shot.');return;}
        const missing=selected.find(r=>!r.title.value.trim()||!r.note.value.trim()||!r.phone.value);
        if(missing){missing.msg.textContent='Enter a title, instructions and a phone for this shot.';missing.phone.focus();return;}
        const s=b.capture_stories.find(x=>x.id===source.value);
        for(const r of selected){
          const ok=await write(t,'shot_assign',{production_id:b.id,id:r.id,story_id:s?.native_id||null,title:r.title.value.trim(),
            instructions:r.note.value.trim(),media_type:r.type.value,device_id:r.phone.value},'Capture assigned.',true);
          if(!valid(t))return;if(!ok){r.msg.textContent='Unconfirmed. Retry to verify this shot.';return;}
          r.sent=true;r.row.disabled=true;r.msg.textContent='Sent to '+r.phone.selectedOptions[0].textContent;source.disabled=true;
        }
        tell(rows.filter(r=>r.sent).length+' capture request(s) sent.');
      };
    }
    function board(b){
      addOption(b);const section=el('section');section.append(el('h2',b.title),el('p',label(b.role)+' · '+label(b.state)));
      if(b.can_manage)section.append(actions(button('+ Production Task',()=>taskForm(b)),button('Request capture',()=>shotForm(b,null,true)),button('Draft shot list from brief',()=>shotForm(b))));
      const rows=el('div');section.append(el('h3','Needs attention'),rows);
      function item(title,why,who,action,run){const a=el('article');a.append(el('strong',title),el('p',why+(who?' · Next: '+who:'')),button(action,run));rows.append(a);}
      const storyTitle=id=>b.stories.find(x=>x.id===id)?.title||'Production';
      const active=b.state==='active';
      const decisions=b.cuts.filter(c=>['pending','changes_requested'].includes(c.state)||(b.can_manage&&c.state==='approved'&&!c.deliveries));
      const cutRow=c=>item(c.title+' · Cut v'+c.version,storyTitle(c.story_id)+' · '+(c.state==='approved'?'Awaiting delivery record':label(c.state)),c.next_actor,c.can_review?(c.state==='approved'?'Prepare delivery':'Review exact cut'):'View exact cut',()=>cutPanel(b,c));
      if(active&&b.role==='owner')decisions.forEach(cutRow);
      const priorityTasks=active?b.tasks.filter(t=>t.mine||t.overdue||t.progress==='blocked'||(b.can_manage&&!t.assignee_id)):[];
      for(const task of priorityTasks)
        item(task.title,storyTitle(task.story_id)+' · '+label(task.progress)+(task.overdue?' · Overdue':'')+' · Priority '+task.priority+'/10',task.assigned_to,'Open task',()=>taskPanel(b,task));
      if(active&&b.role!=='owner')decisions.forEach(cutRow);
      for(const s of b.stories.filter(s=>active&&s.editorial==='needs_review'))item(s.title,'Editorial review requested','Production owner','Open story',()=>storyPanel(b,s));
      for(const c of active?b.captures:[])item(c.title,(c.story||'Production')+' · '+label(c.state),c.next_actor,'Open capture',()=>capturePanel(b,c));
      if(!rows.childElementCount)rows.append(el('p','No outstanding decisions or assignments in this view.'));
      const otherTasks=b.tasks.filter(t=>!priorityTasks.includes(t));
      if(otherTasks.length){const other=el('details');other.append(el('summary','Other team tasks'));
        for(const t of otherTasks)other.append(button(t.title,()=>taskPanel(b,t)));section.append(other);}
      if(b.stories.length)section.append(el('h3','Story status'));
      for(const s of b.stories){
        const card=el('article');card.append(el('strong',s.title),el('p','Editorial review · '+editorial[s.editorial]),el('p',shotSummary(s.captures)),
          el('p',s.open+' open team tasks · '+s.blocked+' blocked'),el('p',s.cuts.length?s.cuts.map(c=>'Cut v'+c.version+' · '+cutStatus(c)).join(' / '):'No shared cut'));
        card.append(button('View story',()=>storyPanel(b,s)));section.append(card);
      }
      if(b.cuts.length){
        const list=el('details');list.append(el('summary','Finished cuts'));
        for(const c of b.cuts)list.append(button(c.title+' · Cut v'+c.version+' · '+cutStatus(c),()=>cutPanel(b,c)));section.append(list);
      }
      return section;
    }
    async function briefing(message='',after=''){
      if(writing||!live())return;const t=after?serial:reset();tell('Loading production work…');
      const finishRead=window.VP3ChatConnectionDiagnosticsV1?.beginReport?.('production',chatScope);
      try{
        const d=await api('specialist_briefing',{...(pid?{production_id:pid}:{}),...(after?{after}:{})},active.signal);
        if(!valid(t))return;body.querySelector('[data-more-boards]')?.remove();
        for(const b of d.boards)body.append(board(b));picker.value=pid;
        if(initialStory){
          const id=initialStory;initialStory='';
          const board=d.boards.find(b=>b.id===pid&&b.role==='owner');
          const story=board?.capture_stories.find(s=>s.id===id||s.native_id===id);
          if(story){finishRead?.('loaded',null,d.boards.length);if(initialView==='cut'&&board.can_manage)storyRoughCut(board,story);else void shotPlan(board,story);return;}
        }
        if(!d.boards.length&&!after)body.append(el('p','No productions are available.'));
        if(d.next){const more=button('More production briefings',()=>briefing('',d.next));more.dataset.moreBoards='';body.append(more);}
        tell(message);finishRead?.('loaded',null,d.boards.length);
      }catch(e){
        if(valid(t))finishRead?.(e.name==='AbortError'?'timed out':[401,403,419].includes(e.status)?'access denied':e.status?'HTTP error':'invalid response',e.status);
        report(e,t);
      }finally{finishRead?.('cancelled');}
    }
    function dispose(){if(dead)return;dead=true;reset();root.remove();
      window.removeEventListener('vp3:participant-selection-changed',dispose);window.removeEventListener('stonefellow:chat-context-changing',dispose);window.removeEventListener('pagehide',dispose);}
    window.addEventListener('vp3:participant-selection-changed',dispose);window.addEventListener('stonefellow:chat-context-changing',dispose);window.addEventListener('pagehide',dispose);
    void briefing();void options();return {dispose};
  }
  window.VP3ProductionSpecialistV1=Object.freeze({mount,receipts});
})();
