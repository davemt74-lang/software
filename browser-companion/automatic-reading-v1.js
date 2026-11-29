/* Paid website consent and all private results stay inside the extension panel. */
(()=>{
  'use strict';
  const bridge=window.VP3PageAgentBridgeV1,view=document.getElementById('agentView');if(!bridge||!view)return;
  const node=(tag,text='')=>{const n=document.createElement(tag);n.textContent=text;return n;};
  const root=node('details');root.className='automatic-reading';root.id='automaticReading';const title=node('summary','Automatic reading');root.append(title);
  const site=node('p'),explanation=node('p','Read the focused page after it settles. Uses your background AI allowance. Suggestions stay here until you review them.'),usage=node('p'),status=node('p');status.setAttribute('role','status');root.append(site,explanation);
  const label=node('label','Daily analyses for this website (UTC reset)'),limit=node('input');limit.type='number';limit.min='1';limit.max='20';limit.value='3';label.append(limit);
  const intervalLabel=node('label','Minimum minutes between analyses'),interval=node('input');interval.type='number';interval.min='2';interval.max='60';interval.value='2';intervalLabel.append(interval);root.append(label,intervalLabel,usage);
  const row=node('div');row.className='orb-actions';const button=(text,fn)=>{const b=node('button',text);b.type='button';b.onclick=()=>run(fn);row.append(b);return b;};
  let current=null,busy=false,epoch=0,request=null,lastReview='';
  async function send(type,extra={}){const r=await chrome.runtime.sendMessage({type,...extra});if(!r?.ok)throw Error(r?.error||'Automatic reading is unavailable.');return r.value;}
  const signature=()=>{const s=bridge.scope();return JSON.stringify([s.connected,s.base_url,s.agent_id,s.conversation_id]);};
  function controls(){const g=current?.grant;enable.disabled=busy||!current?.site||!bridge.scope().connected||current?.annotation?.allowed===false;enable.textContent=g?.armed?'Update website permission':'Enable on this website';pause.disabled=busy||!g?.armed;pauseAll.disabled=busy||!current?.sites?.some(s=>s.enabled);review.disabled=busy||!g?.last?.id;limit.disabled=interval.disabled=busy;}
  async function refresh(){if(busy)return;const e=epoch;const value=await send('auto_status');if(e!==epoch)return;current=value;site.textContent=value.site||'Allow the Agent on a website, then return to this panel.';const g=value.grant;usage.textContent=g?.armed?`${g.used_reads} of ${g.daily_limit} daily analyses used · at least ${g.interval_seconds/60} minutes apart · saved to the selected Agent Chat`:'Automatic reading is paused.';if(g){limit.value=String(g.daily_limit);interval.value=String(g.interval_seconds/60);}if(g?.error)status.textContent=g.error;else if(value.annotation?.allowed===false)status.textContent='Annotation is unavailable or set to When asked. Review Annotation in Chat → Specialists before enabling automatic reading.';controls();}
  async function run(fn){if(busy)return;busy=true;controls();try{await fn();}catch(e){status.textContent=String(e.message||e);}finally{busy=false;controls();await refresh().catch(()=>{});}}
  const enable=button('Enable on this website',async()=>{
    if(bridge.scope().busy)throw Error('Wait for the current Agent response before enabling automatic reading.');
    const original=bridge.scope(),sig=signature(),e=epoch,values=[current?.site,Number(limit.value),Number(interval.value)*60,original.agent_id,original.conversation_id];
    if(!request||request.values!==JSON.stringify(values))request={values:JSON.stringify(values),id:crypto.randomUUID().replaceAll('-','')};
    const g=await send('auto_enable',{payload:{site:values[0],daily_limit:values[1],interval_seconds:values[2],agent_id:original.agent_id,conversation_id:original.conversation_id,request_id:request.id,confirmed:true}});
    try{if(e!==epoch||sig!==signature())throw Error('The Agent Chat changed. Enable this website again in the selected Chat.');await bridge.adoptScope(g.agent_id,g.conversation_id,original.conversation_id===0);if(e!==epoch)throw Error('The Agent Chat changed.');await send('auto_arm',{payload:{id:g.id,generation:g.generation,agent_id:g.agent_id,conversation_id:g.conversation_id}});status.textContent='Enabled for this website in the selected Agent Chat. A quiet dot appears when suggestions are ready.';request=null;}
    catch(e){await send('auto_pause',{site:g.site}).catch(()=>{});throw e;}
  });
  const pause=button('Pause this website',async()=>{epoch++;request=null;await send('auto_pause',{site:current.site});status.textContent='Website paused. Saved suggestions remain available.';});
  const pauseAll=button('Pause all websites',async()=>{epoch++;request=null;await send('auto_pause');status.textContent='All automatic website reading paused.';});
  const review=button('Review saved suggestions',async()=>{const g=current?.grant;if(g?.last?.id)await window.VP3PageActionsV1.openSaved(g.last.id,g);});
  button('Annotation settings',()=>bridge.openAnnotationSettings());
  root.append(row,status);view.prepend(root);
  async function consume(){const r=await send('auto_consume');if(!r||r.id===lastReview)return;await window.VP3PageActionsV1.openSaved(r.id,r);lastReview=r.id;}
  window.VP3AutomaticReadingV1={scopeChanging(){epoch++;request=null;send('auto_pause').then(()=>{status.textContent='Automatic reading paused because you changed Chats.';return refresh();}).catch(e=>{status.textContent=e.message;});}};
  root.addEventListener('toggle',()=>{if(root.open)refresh().catch(e=>{status.textContent=e.message;});});
  chrome.runtime.onMessage.addListener((m,s)=>{if(s.id===chrome.runtime.id&&m?.type==='auto_review_changed'){lastReview='';consume().catch(e=>{status.textContent=e.message;});}});
  chrome.storage.onChanged.addListener((changes,area)=>{if(area==='local'&&(changes.device_token||changes.base_url)){epoch++;current=null;request=null;lastReview='';status.textContent='';usage.textContent='';site.textContent='';controls();}if(area==='local'&&changes.automatic_reading_v1)refresh().catch(()=>{});});
  chrome.tabs.onActivated.addListener(()=>refresh().catch(()=>{}));chrome.tabs.onUpdated.addListener((id,change)=>{if(change.url||change.status==='complete')refresh().catch(()=>{});});
  setInterval(()=>{if(root.open)refresh().catch(()=>{});},15000);refresh().catch(()=>{});consume().catch(e=>{status.textContent=e.message;});
})();
