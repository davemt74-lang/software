// One owner-initiated inventory read for the page. A selection belongs only
// to its workflow form and never changes Chat, the PC default or another job.
(()=>{
  'use strict';
  const rows=Array.from(document.querySelectorAll('[data-local-model-url]'));
  if(!rows.length)return;
  let current=null;
  const choices=inventory=>{
    if(inventory?.version!=='vp3.local-model-inventory.v1'||inventory.state!=='reported'||
        inventory.provider!=='ollama'||inventory.enabled!==true||!Array.isArray(inventory.models)||
        !Array.isArray(inventory.chat_models)||inventory.models.length>256||inventory.chat_models.length>256)return [];
    const available=new Set(inventory.models.map(item=>item?.model));
    return [...new Set(inventory.chat_models.map(item=>item?.model).filter(model=>
      typeof model==='string'&&available.has(model)&&/^[a-zA-Z0-9][a-zA-Z0-9._:/-]{0,159}$/.test(model)&&
      !/[.:-]$/.test(model)&&!model.split('/').some(part=>['','.','..'].includes(part))&&
      !/(?:^|[.:/_-])cloud(?:$|[.:/_-])/i.test(model)))];
  };
  function paint(row,values){
    const field=row.querySelector('select'),selected=field.value;
    field.options.length=1;
    for(const model of values)field.add(new Option(model,model));
    // If the PC changes, preserve the original request. Never turn a
    // missing selection into consent to use another model.
    if(selected&&!values.includes(selected))field.add(new Option(selected+' (unavailable)',selected));
    field.value=selected;
    row.querySelector('[role=status]').textContent=selected&&!values.includes(selected)?
      'This model is unavailable. Select another or wait for it to return.':
      values.length?'A named model must match exactly. No automatic switch to Cloud.':
      'No selectable models reported. Check Ollama on HomeServer.';
  }
  async function refresh(row){
    if(current)return;
    const controller=current=new AbortController();
    const timer=setTimeout(()=>controller.abort(),12000);
    for(const section of rows){
      section.querySelector('[data-refresh-local]').disabled=true;
      section.querySelector('[role=status]').textContent='Checking HomeServer…';
    }
    try{
      const csrf=row.closest('form').querySelector('input[name="csrf_token"]').value;
      const response=await fetch(row.dataset.localModelUrl,{method:'POST',credentials:'same-origin',
        cache:'no-store',redirect:'error',body:new URLSearchParams({csrf_token:csrf}),signal:controller.signal});
      if(!response.ok)throw new Error();
      const data=await response.json();
      if(data.ok!==true)throw new Error();
      if(current===controller)for(const section of rows)paint(section,choices(data.inventory));
    }catch{
      if(current===controller)for(const section of rows){
        section.querySelector('[role=status]').textContent='Could not check HomeServer. Your choice is unchanged.';
      }
    }finally{
      clearTimeout(timer);
      if(current===controller){
        current=null;
        for(const section of rows)section.querySelector('[data-refresh-local]').disabled=false;
      }
    }
  }
  for(const row of rows){
    row.querySelector('[data-refresh-local]').addEventListener('click',()=>refresh(row));
    row.querySelector('select').addEventListener('change',event=>{
      row.querySelector('[role=status]').textContent=event.target.value?
        'Only this model can run the job. No automatic switch to Cloud.':'This job will use the HomeServer default.';
    });
  }
  window.addEventListener('pagehide',()=>{
    current?.abort();current=null;
    for(const row of rows){
      // Keep only the owner's explicit choice if this form is restored from browser history.
      const field=row.querySelector('select'),selected=field.value;
      field.options.length=1;
      if(selected)field.add(new Option(selected,selected,true,true));
      row.querySelector('[data-refresh-local]').disabled=false;
      row.querySelector('[role=status]').textContent=selected?
        'Your model is still selected. Check HomeServer to refresh availability.':
        'Check HomeServer to select a model.';
    }
  });
})();
