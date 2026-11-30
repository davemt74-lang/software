(() => {
  'use strict';
  function mount({host,review,request,upload,displayed,signal}) {
    if(!host||!review||typeof request!=='function')return null;
    const node=(tag,text='')=>{const el=document.createElement(tag);el.textContent=text;return el;};
    const panel=node('section');panel.className='vp3-call-image-review';panel.setAttribute('aria-label','Call image versions and feedback');host.append(panel);
    let state=review,busy=false,closed=false,pending=null,message='',timer=null;
    const seen=new Set(),notifying=new Set(),observers=new Set(),visibilityChecks=new Set();
    const id=()=>crypto.randomUUID();
    const current=()=>!closed&&!signal?.aborted&&panel.isConnected;
    const foreground=()=>{if(!document.hidden)for(const check of visibilityChecks)check();};
    document.addEventListener('visibilitychange',foreground);
    function close(){closed=true;clearTimeout(timer);for(const observer of observers)observer.disconnect();observers.clear();visibilityChecks.clear();document.removeEventListener('visibilitychange',foreground);panel.remove();}
    function observeImage(image,id){
      if(typeof displayed!=='function'||typeof IntersectionObserver!=='function')return;
      const mark=async()=>{
        if(!current()||document.hidden||!image.complete||!image.naturalWidth||seen.has(id)||notifying.has(id))return;
        notifying.add(id);try{await displayed(id);if(current())seen.add(id);}catch{}finally{notifying.delete(id);}
      };
      let visible=false;const observer=new IntersectionObserver(entries=>{visible=entries.some(entry=>entry.isIntersecting&&entry.intersectionRatio>=.5);if(visible)void mark();},{threshold:[.5]});
      observers.add(observer);observer.observe(image);const check=()=>{if(visible)void mark();};visibilityChecks.add(check);image.addEventListener('load',check);
    }
    async function followup(kind){
      if(!current()||busy||pending||!state.selected_id||state.has_reference)return;
      busy=true;message='Posting your image follow-up request…';const fields={kind,request_id:id(),selected_id:state.selected_id,expected_revision:state.revision};render();
      try{const result=await request('call_followup',fields);if(current()){state=result.review;message='The account owner can review and save this request in the original Chat.';}}
      catch(error){if(current())message=error.message;}
      finally{busy=false;if(current())render();}
    }
    signal?.addEventListener('abort',close,{once:true});
    async function refresh(){
      if(!current()||busy)return;
      try{const result=await request('call_review');if(current()){state=result.review;render();}}
      catch(error){if(current()){message=error.message;render();}}
    }
    async function mutate(action,fields={}){
      if(!current()||busy)return;
      const operation=pending||{action,fields:{...fields,expected_revision:state.revision,request_id:id()}};
      pending=operation;busy=true;message='Saving your image request…';render();
      try{
        const result=await request(operation.action,operation.fields);
        if(!current())return;state=result.review;pending=null;
        message=result.queued?'Your revision is queued. The Agent will confirm the result in the conversation.':'Image version selected. Say: Agent, make it…';
      }catch(error){if(current())message=error.transportFailure?'The reply was interrupted. Retry the same saved request to check its result.':error.message;if(!error.transportFailure)pending=null;}
      finally{busy=false;if(current())render();}
    }
    async function attach(file){
      if(!current()||busy||!file)return;
      if(!['image/png','image/jpeg','image/webp'].includes(file.type)||file.size<1||file.size>4*1024*1024){message='Choose a JPEG, PNG or WebP up to 4 MB.';render();return;}
      busy=true;message='Uploading your reference photo…';render();
      try{await upload(file);if(!current())return;const result=await request('call_review');if(!current())return;state=result.review;message='Your photo is selected. Describe one image change below or ask the Agent during this call.';}
      catch(error){if(current())message=error.message;}
      finally{busy=false;if(current())render();}
    }
    function render(){
      if(!current())return;
      const focused=panel.contains(document.activeElement)?document.activeElement?.dataset.reviewFocus:null;
      const oldDraft=panel.querySelector('textarea')?.value??draft;draft=oldDraft;
      panel.replaceChildren();panel.setAttribute('aria-busy',String(busy));
      for(const observer of observers)observer.disconnect();observers.clear();visibilityChecks.clear();
      panel.append(node('h2','Call images'));
      const description=node('p',state.active?`${state.remaining_requests} image ${state.remaining_requests===1?'request':'requests'} left in this call, including revisions.`:'This call has ended or its image permission changed. Saved delivered versions remain available.');panel.append(description);
      const versions=node('div');versions.className='vp3-call-image-versions';
      for(const version of state.versions||[]){
        const card=node('figure'),image=node('img'),caption=node('figcaption',version.label+(version.id===state.selected_id?' · Selected':''));
        const url=new URL(version.asset.url,location.href);if(url.origin!==location.origin||url.username||url.password)continue;
        image.src=url.href;image.alt=version.label;image.loading='lazy';image.decoding='async';
        observeImage(image,version.id);
        const select=node('button','Use '+version.label.toLowerCase());select.type='button';select.disabled=busy||!state.active||Boolean(pending)||version.id===state.selected_id&&!state.has_reference;
        select.dataset.reviewFocus=version.id;select.addEventListener('click',()=>void mutate('call_select',{selected_id:version.id}));
        const save=node('a','Save '+version.label.toLowerCase());save.href=url.href;save.download='';save.rel='noreferrer';
        card.append(image,caption,select,save);versions.append(card);
      }
      panel.append(versions);
      if(state.has_reference)panel.append(node('p','Your uploaded photo is selected as the base for the next revision.'));
      const label=node('label','Request an image change'),text=node('textarea');text.maxLength=1200;text.rows=3;text.placeholder='Make this image look like a watercolor painting';text.value=draft;text.dataset.reviewFocus='prompt';text.disabled=busy||Boolean(pending)||!state.active||!state.remaining_requests;
      text.addEventListener('input',()=>{draft=text.value;});label.append(text);panel.append(label);
      const submit=node('button',pending?'Retry saved request':'Request change');submit.type='button';submit.dataset.reviewFocus='submit';submit.disabled=busy||!state.active||!pending&&!state.remaining_requests;
      submit.addEventListener('click',()=>{if(pending||draft.trim())void mutate('call_revise',{prompt:draft.trim()});else{message='Describe the change first.';render();}});panel.append(submit);
      if(typeof upload==='function'&&state.reference_enabled){
        const file=node('input');file.type='file';file.accept='image/jpeg,image/png,image/webp';file.hidden=true;file.setAttribute('aria-label','Choose a reference photo for this call');file.addEventListener('change',()=>void attach(file.files?.[0]));
        const button=node('button','Use my reference photo');button.type='button';button.disabled=busy||Boolean(pending)||!state.remaining_requests||(state.remaining_photo_uploads??2)<1;button.dataset.reviewFocus='upload';button.addEventListener('click',()=>file.click());
        panel.append(button,file,node('p','Choose your photo to share it with the account owner and use it for image work during this call. Up to 4 MB; two photo uploads per call.'));
      }
      const status=node('p',message);status.setAttribute('role','status');status.setAttribute('aria-live','polite');panel.append(status);
      if(state.followups_available){
        for(const [kind,label]of [['knowledge','Request Knowledge save'],['reminder','Request reminder']]){
          const button=node('button',label);button.type='button';button.disabled=busy||Boolean(pending)||!state.active||!state.selected_id||state.has_reference;
          button.addEventListener('click',()=>void followup(kind));panel.append(button);
        }
      }
      const reload=node('button','Refresh image versions');reload.type='button';reload.disabled=busy;reload.dataset.reviewFocus='refresh';reload.addEventListener('click',()=>void refresh());panel.append(reload);
      if(focused)Array.from(panel.querySelectorAll('[data-review-focus]')).find(el=>el.dataset.reviewFocus===focused)?.focus({preventScroll:true});
    }
    let draft='';render();
    const schedule=()=>{clearTimeout(timer);if(current()&&state.active)timer=setTimeout(async()=>{if(document.visibilityState!=='hidden')await refresh();schedule();},10000);};schedule();
    return Object.freeze({close,refresh});
  }
  window.VP3CallImageReviewV1=Object.freeze({mount});
})();
