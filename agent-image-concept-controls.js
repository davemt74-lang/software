(() => {
  'use strict';
  if(window.VP3ImageConceptAction)return;
  window.VP3ImageConceptAction=async function(scope,action,extra={}){
    const config=window.VP3_IMAGE_STUDIO_V1||window.VP3_ORB_CONFIG;
    if(!config||String(config.ownerKey)!==String(scope.owner)||Number(config.agentId)!==scope.agent
      ||!scope.binding||config.workingAttentionBinding!==scope.binding||!scope.cid)throw new Error('Reopen the current private Chat.');
    const endpoint=config.imageStudioEndpoint||config.endpoint;
    if(!endpoint||new URL(endpoint,location.href).origin!==location.origin)throw new Error('Image settings are unavailable.');
    const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':scope.binding},
      body:JSON.stringify({...extra,action,owner_key:String(scope.owner),agent_id:scope.agent,conversation_id:scope.cid,csrf_token:config.csrf})});
    const data=await response.json().catch(()=>null);
    if(!data)throw new Error('Image Studio did not confirm the request. Check Image History for its status.');
    if(!response.ok||data?.ok!==true||!data.state)throw new Error(data?.error||'Refresh image status and try again.');
    return data.state;
  };
  window.VP3ImageConceptControls=Object.freeze({mount(container,scope,current){
    const label=document.createElement('label'),toggle=document.createElement('input'),feedback=document.createElement('p');
    toggle.type='checkbox';toggle.disabled=true;
    label.append(toggle,document.createTextNode(' Auto-create suggested images'));
    const help=document.createElement('p');
    help.textContent='Uses your image allowance for new concepts and posts completed images in this private Chat.';
    feedback.setAttribute('role','status');container.append(label,help,feedback);
    async function update(action){
      toggle.disabled=true;
      try{
        const state=await window.VP3ImageConceptAction(scope,action,action==='auto_set'?{enabled:toggle.checked}:{});
        if(!current())return;
        if(typeof state.enabled!=='boolean')throw new Error('Reopen image settings to refresh.');
        toggle.checked=state.enabled;toggle.disabled=false;
        feedback.textContent=!state.enabled?'Auto-create is off.':
          state.blocked?'Auto-create is on but paused. '+state.blocked:'Auto-create is on.';
      }catch(error){
        if(!current())return;
        feedback.textContent=error.message;
        if(action==='auto_set')await update('auto_state');
      }
    }
    toggle.addEventListener('change',()=>{if(current())void update('auto_set');});
    void update('auto_state');
  }});
})();
