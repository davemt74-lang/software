(() => {
  'use strict';
  if (window.VP3ProductionVideoV1) return;
  const node = (tag,text='') => {
    const element=document.createElement(tag);
    element.textContent=text;
    return element;
  };
  const button = (label,onClick) => {
    const control=node('button',label);
    control.type='button';
    control.addEventListener('click',onClick);
    return control;
  };
  function field(form,labelText) {
    const label=node('label'),select=node('select'),text=node('span',labelText);
    text.id='production-video-label-'+form.querySelectorAll('select').length;
    select.setAttribute('aria-labelledby',text.id);
    label.append(text,select);form.append(label);
    return select;
  }
  function addOptions(select,items) {
    for (const item of items) {
      if (!/^[a-f0-9]{32}$/.test(item.id) || typeof item.title!=='string') continue;
      const option=node('option',item.title);
      option.value=item.id;
      select.append(option);
    }
  }

  function open({trigger,endpoint,csrf,binding,source,current}) {
    if (!current() || document.querySelector('.production-video-dialog')) return;
    const api=new URL(endpoint,location.href);
    if (api.origin!==location.origin || !api.pathname.endsWith('/api/production-desk-v1.php')) return;
    const dialog=node('dialog');
    dialog.className='production-video-dialog';
    const title=node('h2','Add video to production');title.id='production-video-dialog-title';
    dialog.setAttribute('aria-labelledby',title.id);
    const close=button('Close',()=>dialog.close());
    const header=node('header');header.append(title,close);
    const form=node('form');
    const production=field(form,'Production');
    production.append(new Option('Choose a production',''));production.required=true;
    const moreProductions=button('More productions',()=>void loadProductions(productionNext));
    form.append(moreProductions);
    const story=field(form,'Story (optional)');
    story.append(new Option('No story',''));
    const moreStories=button('More stories',()=>void loadStories(storyNext));
    form.append(moreStories);
    const sharing=field(form,'Sharing');
    sharing.append(new Option('Private draft','private'),new Option('Share with production team','team'));
    const submit=node('button','Save private draft');submit.type='submit';
    submit.className='production-video-submit';
    const state=node('p');state.setAttribute('role','status');
    const result=node('div');
    let retryLoad=null;
    const retry=button('Retry loading destinations',()=>retryLoad?.());retry.hidden=true;
    form.append(submit);dialog.append(header,form,state,retry,result);
    document.body.append(dialog);dialog.showModal();
    let dead=false,loading=false,submitting=false,productionNext='',storyNext='',storyGeneration=0;
    const requests=new Set(),intents=new Map();
    const active=()=>!dead && dialog.open && dialog.isConnected && current();
    function sync() {
      const disabled=submitting||loading;
      production.disabled=disabled;story.disabled=disabled||!production.value;
      sharing.disabled=submitting;
      moreProductions.hidden=!productionNext;moreStories.hidden=!storyNext||!production.value;
      moreProductions.disabled=disabled;moreStories.disabled=disabled;
      submit.disabled=disabled||!production.value;
      submit.textContent=sharing.value==='team'?'Share for review':'Save private draft';
    }
    function dispose() {
      if (dead) return;
      dead=true;
      for (const controller of requests) controller.abort();
      for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','pagehide']) {
        window.removeEventListener(event,dismiss);
      }
      dialog.remove();
      if (current()) trigger.focus({preventScroll:true});
    }
    function dismiss() {if(dialog.open)dialog.close();dispose();}
    dialog.addEventListener('close',dispose,{once:true});
    for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','pagehide']) {
      window.addEventListener(event,dismiss);
    }
    async function request(action,fields) {
      if (!active()) throw new Error('Reopen the export in your current Chat.');
      const controller=new AbortController();requests.add(controller);
      const timeout=setTimeout(()=>controller.abort(),20000);
      try {
        const response=await fetch(api,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
          headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding},
          body:JSON.stringify({action,csrf_token:csrf,...source,...fields})});
        const data=await response.json();
        if (!active()) throw new Error('The Chat context changed.');
        if (!response.ok||!data.ok) throw new Error(data.error||'The video delivery could not be confirmed.');
        return data;
      } finally {clearTimeout(timeout);requests.delete(controller);}
    }
    function errorMessage(error) {
      if (active()) state.textContent=error.name==='AbortError'?'The response timed out. Retry to confirm the saved result.':error.message;
    }
    async function loadProductions(after='') {
      if (loading||submitting||!active()) return;
      loading=true;retry.hidden=true;state.textContent='Loading productions…';sync();
      try {
        const page=await request('video_destinations',after?{after}:{});
        addOptions(production,page.productions);
        productionNext=page.next;
        state.textContent=production.options.length===1&&!productionNext?'No active productions available to contribute to.':'';
      } catch (error) {errorMessage(error);if(active()){retryLoad=()=>loadProductions(after);retry.hidden=false;}}
      finally {loading=false;if(active())sync();}
    }
    async function loadStories(after='') {
      if (loading||submitting||!active()||!production.value) return;
      const pid=production.value,mine=++storyGeneration;
      loading=true;retry.hidden=true;state.textContent='Loading stories…';sync();
      try {
        const page=await request('video_destinations',{production_id:pid,...(after?{after}:{})});
        if (mine!==storyGeneration||production.value!==pid) return;
        addOptions(story,page.stories);storyNext=page.next;
        state.textContent='';
      } catch (error) {errorMessage(error);if(active()){retryLoad=()=>loadStories(after);retry.hidden=false;}}
      finally {loading=false;if(active())sync();}
    }
    production.addEventListener('change',()=>{
      story.replaceChildren(new Option('No story',''));storyNext='';result.replaceChildren();
      if(production.value)void loadStories();else sync();
    });
    sharing.addEventListener('change',sync);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if (!event.isTrusted||loading||submitting||!active()||!production.value) return;
      const fields={production_id:production.value,story_id:story.value||null,shared:sharing.value==='team'};
      const key=JSON.stringify(fields);
      if (!intents.has(key)) intents.set(key,crypto.randomUUID().replaceAll('-',''));
      submitting=true;state.textContent='Saving video…';result.replaceChildren();sync();
      try {
        const saved=await request('video_attach',{...fields,operation_id:intents.get(key)});
        if (!/^[a-f0-9]{32}$/.test(saved.id)||!Number.isSafeInteger(saved.version)||saved.version<1) {
          throw new Error('The saved contribution could not be verified.');
        }
        intents.delete(key);
        state.textContent=saved.already_added?'Version '+saved.version+' is already on this desk ('+(saved.shared?'shared':'private')+').'
          :'Version '+saved.version+(saved.shared?' shared for review.':' saved as a private draft.');
        const href=new URL('../production-desk.php',api);
        href.searchParams.set('production',fields.production_id);href.searchParams.set('source',saved.id);
        const link=node('a','Open in Production Desk');link.href=href.href;
        result.append(link);
      } catch (error) {errorMessage(error);}
      finally {submitting=false;if(active())sync();}
    });
    sync();
    void loadProductions();
  }

  window.VP3ProductionVideoV1=Object.freeze({open});
})();
