/* TEST MODE tracks owner workspace tabs, never the credential-only companion app. */
(() => {
  'use strict';
  const cfg=window.VP3_PHONE_TEST_MODE_V1;if(!cfg||window.VP3PhoneTestMode||window!==top)return;
  const endpoint=new URL(cfg.endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const owner=Number(cfg.owner_id),binding=String(cfg.binding||''),tab=crypto.randomUUID().replaceAll('-','');
  let sequence=0,disposed=false,denied=false,state=null,visible=false,inFlight=false,pulseFlight=false,armId=null,agent=Number(cfg.agent_id||0),error='';
  const draft={phone:null,line:null,device:null,request:false,image:false,conversation:false,consent:false};let lastFocus=null;
  const panel=document.createElement('section');panel.className='vp3-phone-test-mode';panel.hidden=true;panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Background TEST MODE');panel.setAttribute('aria-modal','true');document.body.append(panel);
  const backdrop=document.createElement('div');backdrop.className='vp3-phone-test-backdrop';backdrop.hidden=true;document.body.append(backdrop);backdrop.addEventListener('click',close);
  const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
  const current=()=>!disposed&&!denied&&window.VP3_PHONE_TEST_MODE_V1===cfg&&Number(cfg.owner_id)===owner&&String(cfg.binding||'')===binding;
  async function api(body=null,keepalive=false){
    const url=new URL(endpoint.href);if(!body){url.searchParams.set('agent_id',String(agent));url.searchParams.set('action','state');}
    const response=await fetch(url.href,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',keepalive,signal:keepalive?undefined:AbortSignal.timeout(15000),
      headers:{'X-VP3-Working-Attention':binding,...(body?{'Content-Type':'application/json'}:{})},
      body:body?JSON.stringify({...body,agent_id:agent,csrf_token:cfg.csrf}):undefined});
    const data=await response.json();if([401,403,419].includes(response.status)){denied=true;close();}
    // Only the idempotent tab heartbeat has a bounded busy retry. Never
    // replay an arm, cancel, number edit or a departing tab's close.
    if(body?.action==='tab'&&!body.closed&&response.status===409&&response.headers.get('Retry-After')==='2')
      return {tabBusy:true};
    if(!response.ok||data.ok!==true||data.owner_user_id!==owner)throw Error(data.error||'TEST MODE could not be refreshed.');return data;
  }
  let busyRetry;
  async function pulse(closed=false,retrying=false){
    if(!current()||pulseFlight&&!closed)return;if(!closed)pulseFlight=true;
    clearTimeout(busyRetry);
    const seq=++sequence;
    try{
      const result=await api({action:'tab',tab_id:tab,sequence:seq,closed},closed);
      if(!retrying&&result.tabBusy&&seq===sequence&&current()){
        busyRetry=setTimeout(()=>{if(seq===sequence)void pulse(false,true)},2000);
      }
    }catch(_){}finally{if(!closed)pulseFlight=false;}
  }
  const time=value=>value?new Date(value*1000).toLocaleTimeString():'—';
  function action(host,label,fn){const b=make('button',label);b.type='button';b.addEventListener('click',fn);host.append(b);return b;}
  function field(form,label,type='text'){const wrap=make('label',label),input=document.createElement('input');input.type=type;input.setAttribute('aria-label',label);wrap.append(input);form.append(wrap);return input;}
  function render(poll=false){
    if(!visible||poll&&panel.contains(document.activeElement)&&document.activeElement.closest('form'))return;
    const scroll=panel.scrollTop,expanded=[...panel.querySelectorAll('details')].map(n=>n.open);panel.replaceChildren();
    const header=make('header');header.append(make('h2','Background TEST MODE'));action(header,'Close',close);panel.append(header);
    panel.append(make('p','One test call to your saved admin number, 30 seconds after all registered VP3 workspace tabs close. Reopening a tab restarts the wait. Your companion app can stay open.'));
    panel.append(make('p','Refresh your other open VP3 tabs before arming. Browser crashes use a 95-second heartbeat expiry, so their calls take longer. A busy server worker can also start late.'));
    const feedback=make('p',error);feedback.setAttribute('role','status');panel.append(feedback);
    if(!state){action(panel,'Retry',()=>void refresh());return;}
    const run=state.run;
    if(run){
      const report=make('section');report.className='vp3-phone-test-report';report.append(make('h3','Latest test: '+run.state.replaceAll('_',' ')));
      if(run.result.failure)report.append(make('p',run.result.failure));
      if(run.state==='expired')report.append(make('p','This one-shot test expired. It will not place a late call.'));
      report.append(make('p',`${run.tabs.open_tabs} workspace tab(s) open · Last worker check ${time(run.worker_epoch)} · Due ${time(run.due_epoch)}`));
      if(run.result.call_audio==='greeting_prepared')report.append(make('p','Call audio: greeting prepared for the carrier. Playback is not independently verified.'));
      const labels={conversation:'Agent conversation',call:'Phone call',model:'Agent model route',request:'Companion request',image:'Test image'};
      for(const [key,label] of Object.entries(labels)){
        const line=make('p',label+': '+String(run.result[key]||'off').replaceAll('_',' '));
        if(run.result[key+'_reason'])line.append(make('small',' · '+run.result[key+'_reason']));report.append(line);
      }
      for(const step of ['request','image'])if(run.result[step+'_notification']){
        const label=step==='image'?'Image notification':'Request notification',status=String(run.result[step+'_notification']).replaceAll('_',' ');
        report.append(make('p',label+': '+status+(run.result[step+'_notification_reason']?' · '+run.result[step+'_notification_reason']:'')));
      }
      if(run.result.notification_worker_code)report.append(make('p','Notification sender: '+(run.result.notification_worker_code==='runtime_requires_php82'?'Use a PHP 8.2 or newer CLI for image/request notifications.':String(run.result.notification_worker_code).replaceAll('_',' '))));
      if(run.result.model_route)report.append(make('p','Model route: '+run.result.model_route));
      if(run.result.request_receipt)report.append(make('p','Companion request receipt: '+run.result.request_receipt));
      if(run.result.generation_id)report.append(make('p','Saved image job: '+run.result.generation_id));
      if(run.result.image_generated_epoch)report.append(make('p','Image generated and saved: verified '+time(run.result.image_saved_epoch)));
      if(run.result.image_opened_epoch)report.append(make('p','Image opened: '+time(run.result.image_opened_epoch)));
      else if(run.result.image==='inbox')report.append(make('p','Image saved and sent to Inbox. No opened receipt yet.'));
      if(['waiting_tabs','countdown'].includes(run.state))action(report,'Cancel pending test',()=>void mutate({action:'cancel',test_id:run.test_id}));
      action(report,'Copy test report',()=>void navigator.clipboard.writeText(JSON.stringify(run,null,2)));panel.append(report);
    }
    const setup=make('details');setup.open=!run||!['waiting_tabs','countdown','running'].includes(run.state);setup.append(make('summary','Set up one TEST MODE run'));
    const phoneForm=make('form'),number=field(phoneForm,'Your admin phone number','tel');number.value=draft.phone??state.phone_e164;number.maxLength=64;
    number.addEventListener('input',()=>{draft.phone=number.value;});
    const save=make('button','Save number');save.type='submit';phoneForm.append(save);
    phoneForm.addEventListener('submit',event=>{event.preventDefault();void mutate({action:'save_number',phone_e164:number.value,expected_revision:String(state.revision)});});setup.append(phoneForm);
    const form=make('form');
    const lineLabel=make('label','Assigned caller line'),line=make('select');line.setAttribute('aria-label','Assigned caller line');
    for(const n of state.numbers.filter(n=>n.voice_enabled)){const opt=make('option',n.phone_e164+' · '+n.agent_name);opt.value=String(n.id);line.append(opt);}lineLabel.append(line);form.append(lineLabel);
    if([...line.options].some(n=>n.value===draft.line))line.value=draft.line;line.addEventListener('change',()=>{draft.line=line.value;updateArm();});
    const deviceLabel=make('label','Companion app'),device=make('select');device.setAttribute('aria-label','Companion app');
    for(const d of state.devices){const opt=make('option',d.name+' · #'+d.id.slice(0,8));opt.value=d.id;device.append(opt);}deviceLabel.append(device);form.append(deviceLabel);
    if([...device.options].some(n=>n.value===draft.device))device.value=draft.device;device.addEventListener('change',()=>{draft.device=device.value;});
    const conversation=field(form,'Talk with my Agent during this test (up to 3 minutes)','checkbox');
    conversation.checked=draft.conversation;conversation.addEventListener('change',()=>{draft.conversation=conversation.checked;});
    form.append(make('p','Conversation is optional. Your spoken replies are transcribed privately for this short test; the call is not recorded. The image finishes after an active test conversation. Otherwise the call plays a fixed greeting and ends.'));
    const request=field(form,'Send a confirmation request to this companion app','checkbox');
    const image=field(form,'Generate one test image and send it to this companion Inbox','checkbox');
    request.checked=draft.request;image.checked=draft.image;
    request.addEventListener('change',()=>{draft.request=request.checked;});image.addEventListener('change',()=>{draft.image=image.checked;});
    request.disabled=image.disabled=!state.devices.length;
    const alertHint=make('p');function updateAlertHint(){const selected=state.devices.find(d=>d.id===device.value);
      alertHint.textContent=selected?.inbox_notifications_enabled?'Image alerts are enabled for this companion.':'For an image notification, turn on Notifications on the companion Agent tab. Request alerts are separate.';}
    device.addEventListener('change',updateAlertHint);updateAlertHint();form.append(alertHint);
    form.append(make('p','Test image: a blue orb over the Phoenix desert at sunset. The Image Specialist saves one private image and sends it to Inbox. No recording or microphone capture.'));
    const consent=field(form,'This is my number. I approve one TEST MODE call and the selected steps; carrier and AI usage may be charged.','checkbox');
    consent.checked=draft.consent;
    const arm=make('button','Arm TEST MODE');arm.type='submit';arm.disabled=true;
    function updateArm(){arm.disabled=!consent.checked||!state.phone_e164||!line.value||Boolean(run&&['waiting_tabs','countdown','running'].includes(run.state));}
    consent.addEventListener('change',()=>{draft.consent=consent.checked;updateArm();});updateArm();
    form.append(arm);form.addEventListener('submit',event=>{event.preventDefault();if(!consent.checked||arm.disabled)return;
      armId||=crypto.randomUUID().replaceAll('-','');void mutate({action:'arm',mode:'TEST MODE',confirmed:true,request_id:armId,number_id:Number(line.value),
        conversation_id:Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()||window.VP3_ORB_ADAPTER?.conversationRef?.()?.id||0),phone_revision:state.phone_revision,device_id:device.value,request:request.checked,image:image.checked,conversation:conversation.checked});});setup.append(form);panel.append(setup);
    const worker=make('details');worker.append(make('summary','Server worker setup'));
    worker.append(make('p',state.worker?.fresh?'The dedicated TEST MODE runner was observed recently.':'No recent dedicated TEST MODE runner was observed. The main Cloud Agent worker can also run armed tests.'));
    worker.append(make('p','For an isolated test, start this PHP CLI command on the server. It runs TEST MODE only for up to ten minutes, including this test’s selected notifications; it does not run normal scheduled calls.'));
    worker.append(make('code',state.worker_command));action(worker,'Copy worker command',()=>void navigator.clipboard.writeText(state.worker_command));panel.append(worker);
    action(panel,'Refresh test status',()=>void refresh());
    [...panel.querySelectorAll('details')].forEach((n,i)=>{if(expanded[i]!==undefined)n.open=expanded[i];});panel.scrollTop=scroll;
  }
  async function refresh(){if(!visible||!current()||inFlight)return;inFlight=true;
    try{const data=await api();if(!current()||!visible)return;state=data.state;render(true);}
    catch(e){if(visible){error=e.message;render();}}finally{inFlight=false;}}
  async function mutate(body){if(inFlight||!current())return;inFlight=true;
    try{const data=await api(body);if(!current())return;state=data.state;error=body.action==='arm'?'TEST MODE armed. Wait for a worker check-in, then close all VP3 workspace tabs.':'';
      if(body.action==='arm'){armId=null;draft.consent=false;}if(body.action==='save_number')draft.phone=state.phone_e164;render();if(body.action==='arm')panel.scrollTop=0;}
    catch(e){error=e.message;render();}finally{inFlight=false;}}
  function close(){visible=false;panel.hidden=backdrop.hidden=true;lastFocus?.focus?.({preventScroll:true});}
  function open(){if(!current())return false;agent=Number(window.STONEFELLOW_CHAT?.agentId??window.VP3_ORB_CONFIG?.agentId??cfg.agent_id??0);
    lastFocus=document.activeElement;visible=true;panel.hidden=backdrop.hidden=false;render();panel.querySelector('button')?.focus({preventScroll:true});void refresh();return true;}
  panel.addEventListener('keydown',event=>{if(event.key==='Escape'){event.preventDefault();close();}else if(event.key==='Tab'){
    const nodes=[...panel.querySelectorAll('button,input,select,summary')].filter(n=>!n.disabled&&n.getClientRects().length),first=nodes[0],last=nodes.at(-1);
    if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus();}
  }});
  function addButton(){const header=document.querySelector('#vp3PhoneWorkspace .vp3-phone-header');if(header&&!header.querySelector('[data-phone-test-mode]')){
    const b=make('button','TEST MODE');b.type='button';b.dataset.phoneTestMode='';b.addEventListener('click',open);header.insertBefore(b,header.querySelector('button'));}}
  const beat=setInterval(()=>void pulse(),10000),refreshTimer=setInterval(()=>void refresh(),5000);
  window.addEventListener('pagehide',()=>{void pulse(true);});window.addEventListener('pageshow',()=>void pulse());
  window.addEventListener('online',()=>void pulse());window.addEventListener('vp3:phone-workspace-ready',addButton);
  for(const name of ['stonefellow:session-expired','stonefellow:logout'])window.addEventListener(name,()=>{void pulse(true);disposed=true;clearInterval(beat);clearInterval(refreshTimer);close();});
  new MutationObserver(addButton).observe(document.body,{childList:true,subtree:true});
  window.VP3PhoneTestMode=Object.freeze({open,close});addButton();void pulse();
})();
