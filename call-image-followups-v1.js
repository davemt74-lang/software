(() => {
  'use strict';
  const mounted=new WeakMap();
  function mount({host,generationId,request,current}){
    if(!host||typeof request!=='function')return;
    const retained=mounted.get(host);if(retained?.generationId===generationId&&retained.current()){host.append(retained.root);return;}
    const node=(tag,text='')=>{const el=document.createElement(tag);el.textContent=text;return el;};
    const root=node('section');root.className='vp3-call-image-followups';host.append(root);mounted.set(host,{generationId,root,current});
    let summary=null,options=null,busy=false,open=false,message='';const drafts=new Map(),preparations=new Map();
    const alive=()=>root.isConnected&&current();
    const action=async(kind,fields={})=>{
      if(!alive()||busy)return;busy=true;message='Checking the saved call images…';paint();
      try{const result=await request(kind,{generation_id:generationId,...fields});if(!alive())return;if(result.summary)summary=result.summary;if(result.options)options=result.options;message='';return true;}
      catch(error){if(alive())message=error.transportFailure?'The reply was interrupted. Retry this same image action to check its result.':error.message;return false;}
      finally{busy=false;if(alive())paint();}
    };
    function field(parent,label,value,key,save,type='text'){
      const box=node('label',label),input=node('input');input.type=type;input.value=value||'';input.disabled=busy;input.dataset.followupFocus=key;
      input.addEventListener('input',()=>save(input.value));box.append(input);parent.append(box);return input;
    }
    function choices(parent,label,value,items,key,save){
      const box=node('label',label),select=node('select');select.dataset.followupFocus=key;select.disabled=busy;select.setAttribute('aria-label',label);
      for(const item of items){const option=node('option',item.title);option.value=String(item.id);select.append(option);}select.value=String(value);select.addEventListener('change',()=>save(select.value));box.append(select);parent.append(box);
    }
    async function save(proposal,draft,cancel=false){
      if(!alive()||busy)return;
      const retrying=Boolean(draft.pending);
      const payload=draft.pending||{proposal_id:proposal.id,source_hash:proposal.source_hash,confirmed:true,
        ...(!cancel&&proposal.kind==='knowledge'?{title:draft.title,folder_id:Number(draft.folder),project_id:draft.project}:{}),
        ...(!cancel&&proposal.kind==='reminder'?{schedule:{title:draft.title,timezone:draft.zone,start_local:draft.date.length===16?draft.date+':00':draft.date,recurrence:'none',delivery:'chat'}}:{})};
      draft.pending=payload;if(!retrying)draft.cancel=cancel;busy=true;message='Saving your reviewed follow-up…';paint();
      try{const result=await request(draft.cancel?'call_followup_cancel':'call_followup_save',{generation_id:proposal.generation_id,...payload});if(!alive())return;summary=result.summary;draft.pending=null;message=draft.cancel?'Follow-up cancelled.':'Follow-up saved.';}
      catch(error){if(alive())message=error.message;if(!error.transportFailure)draft.pending=null;}
      finally{busy=false;if(alive())paint();}
    }
    function paint(){
      if(!alive())return;const focus=root.contains(document.activeElement)?document.activeElement.dataset.followupFocus:null;root.replaceChildren();root.setAttribute('aria-busy',String(busy));
      const toggle=node('button',open?'Close call image summary':'Call image summary');toggle.type='button';toggle.disabled=busy;toggle.addEventListener('click',event=>{if(!event.isTrusted)return;open=!open;if(open&&!summary)void action('call_summary');else paint();});root.append(toggle);
      if(!open)return;
      root.append(node('h3','Saved call images'));
      if(summary){
        for(const image of summary.images){
          const item=node('article');item.className='vp3-call-image-summary-row';item.append(node('strong',image.label+(image.selected?' · Chosen version':'')));
          const delivery={inbox:'Delivered to phone Inbox',blocked:'Phone delivery blocked',none:'Phone sharing was off',pending:'Delivery pending'}[image.delivery]||'Delivery unavailable';
          item.append(node('p',image.status.replaceAll('_',' ')+' · '+delivery));
          if(image.displayed_at)item.append(node('p','Displayed on the approved phone · '+new Date(image.displayed_at).toLocaleString()));
          if(image.asset?.available&&image.asset.url){const url=new URL(image.asset.url,location.href);if(url.origin===location.origin&&!url.username&&!url.password){const preview=node('img');preview.src=url.href;preview.alt=image.label;preview.loading='lazy';const link=node('a','Open '+image.label.toLowerCase());link.href=url.href;item.append(preview,link);}}
          if(image.parent_id)item.append(node('p','Revision of an earlier call image.'));
          if(image.status==='completed')for(const [kind,label]of [['knowledge','Save to Knowledge'],['reminder','Set review reminder']]){
            const button=node('button',label);button.type='button';button.disabled=busy;button.addEventListener('click',event=>{if(!event.isTrusted)return;const key=image.id+':'+kind;if(!preparations.has(key))preparations.set(key,crypto.randomUUID());void action('call_followup_prepare',{generation_id:image.id,kind,request_id:preparations.get(key)}).then(success=>{if(success){preparations.delete(key);if(alive()&&!options)void action('call_followup_options');}});});item.append(button);
          }
          root.append(item);
        }
        if(summary.followups.length)root.append(node('h3','Image follow-ups'));
        for(const proposal of summary.followups){
          const row=node('section');row.className='vp3-call-image-followup-proposal';row.append(node('strong',proposal.kind==='knowledge'?'Knowledge review':'Reminder review'),node('p',proposal.request));
          if(proposal.state!=='pending'){
            row.append(node('p',proposal.state==='cancelled'?'Cancelled':proposal.result?.kind==='knowledge'?'Saved to Knowledge #'+proposal.result.id:'Saved reminder #'+proposal.result?.id));
            if(proposal.result?.url){const url=new URL(proposal.result.url,location.href);if(url.origin===location.origin){const link=node('a','Open saved result');link.href=url.href;row.append(link);}}
          }else{
            let draft=drafts.get(proposal.id);
            if(!draft){draft={title:'Review call image',folder:0,project:'',date:'',zone:Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC',pending:null};drafts.set(proposal.id,draft);}
            field(row,proposal.kind==='knowledge'?'Knowledge title':'Reminder title',draft.title,proposal.id+'-title',value=>{draft.title=value;}).maxLength=proposal.kind==='knowledge'?190:240;
            if(proposal.kind==='knowledge'){
              if(options){choices(row,'Knowledge folder',draft.folder,[{id:0,title:'Unfiled personal Knowledge'},...options.folders],proposal.id+'-folder',value=>{draft.folder=Number(value);});choices(row,'Project',draft.project,[{id:'',title:'No project'},...options.projects],proposal.id+'-project',value=>{draft.project=value;});}
              else{row.append(node('p','Destination: Unfiled personal Knowledge.'));const load=node('button','Choose Knowledge destination');load.type='button';load.disabled=busy;load.addEventListener('click',()=>void action('call_followup_options'));row.append(load);}
            }else{
              field(row,'Reminder date and time',draft.date,proposal.id+'-date',value=>{draft.date=value;},'datetime-local');
              const zones=[...new Set([draft.zone,'UTC',...(Intl.supportedValuesOf?.('timeZone')||[])])];choices(row,'Reminder timezone',draft.zone,zones.map(zone=>({id:zone,title:zone})),proposal.id+'-zone',value=>{draft.zone=value;});
              row.append(node('p','One reminder in the original private Chat.'));
            }
            if(draft.pending)for(const input of row.querySelectorAll('input,select'))input.disabled=true;
            const confirm=node('button',draft.pending?'Retry saved decision':proposal.kind==='knowledge'?'Save Knowledge note':'Save reminder');confirm.type='button';confirm.disabled=busy||proposal.kind==='knowledge'&&options?.knowledge_enabled===false;
            confirm.addEventListener('click',event=>{if(event.isTrusted)void save(proposal,draft);});row.append(confirm);
            const cancel=node('button','Cancel follow-up');cancel.type='button';cancel.disabled=busy||Boolean(draft.pending);cancel.addEventListener('click',event=>{if(event.isTrusted)void save(proposal,draft,true);});row.append(cancel);
          }
          root.append(row);
        }
      }
      const status=node('p',message);status.setAttribute('role','status');status.setAttribute('aria-live','polite');root.append(status);
      const refresh=node('button','Refresh saved call summary');refresh.type='button';refresh.disabled=busy;refresh.addEventListener('click',()=>void action('call_summary'));root.append(refresh);
      if(focus)Array.from(root.querySelectorAll('[data-followup-focus]')).find(el=>el.dataset.followupFocus===focus)?.focus({preventScroll:true});
    }
    paint();
  }
  window.VP3CallImageFollowupsV1=Object.freeze({mount});
})();
