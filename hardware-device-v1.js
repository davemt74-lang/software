(() => {
  'use strict';
  const protocol='vp3.device.v1';
  const profiles=Object.fromEntries(Object.entries(window.VP3_HARDWARE_OWNED_V1?.deviceProfiles||{}).map(([id,p])=>[id,{label:p.label,parts:p.components}]));
  const permissionLabels={'device.connect':'Connect to VP3','device.state.report':'Share component readiness','announcement.receive':'Receive connection tests','announcement.acknowledge':'Acknowledge connection tests'};
  const n=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=String(text);if(cls)e.className=cls;return e;};
  const b=(text,work,primary=false)=>{const e=n('button',text,'vho-button'+(primary?' primary':''));e.type='button';e.addEventListener('click',work);return e;};
  const label=(text,input)=>{const e=n('label',undefined,'vho-label');input.setAttribute('aria-label',text);e.append(n('span',text),input);return e;};
  const words=value=>String(value||'unknown').replaceAll('_',' ').replace(/^./,v=>v.toUpperCase());
  const stamp=value=>value?new Date(value).toLocaleString():'Not received';
  const uuid=()=>crypto.randomUUID();
  const verifier=()=>[...crypto.getRandomValues(new Uint8Array(32))].map(v=>v.toString(16).padStart(2,'0')).join('');
  const chat=()=>Number((window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY)?.conversationId?.()||0);
  const endpoint=(value,suffix)=>{const u=new URL(value,location.href);if(u.origin!==location.origin||u.username||u.password||u.search||u.hash||!u.pathname.endsWith(suffix))throw new Error('The device endpoint needs a page refresh.');return u.href;};
  function mount(parent,cfg){
    const section=n('section',undefined,'vkd-section');section.dataset.kitConnections='1';parent.append(section);
    const heading=n('div',undefined,'vho-titlebar');heading.append(n('h3',cfg.unitId?'Kit connection':'Your device connections'));
    const message=n('p','Loading device connections…','vho-status');message.setAttribute('role','status');message.setAttribute('aria-live','polite');
    const cards=n('div',undefined,'vho-grid vkd-grid'),controls=n('div',undefined,'vho-actions'),pairBox=n('section',undefined,'vho-card vkd-pair'),settings=n('section',undefined,'vho-card vkd-settings');
    settings.hidden=true;section.append(heading,message,controls,cards,pairBox,settings);
    const ownerEndpoint=endpoint(cfg.endpoint,'/api/hardware-owned-devices-v1.php'),deviceEndpoint=endpoint(cfg.deviceEndpoint,'/api/device-link-v1.php');
    let disposed=false,busy=false,epoch=0,devices=[],units=[],review=null,lastRefresh=0,refreshing=false,serverEpoch=Date.now(),serverMono=performance.now();
    const serverNow=()=>serverEpoch+performance.now()-serverMono,simButtons=new Map();
    const controller=new AbortController(),simulators=new Map(),testRequests=new Map();
    const active=()=>!disposed&&section.isConnected&&cfg.isActive();
    const guide=cfg.unitId&&!cfg.product?window.VP3KitGuideV1?.mount(section,{unitId:cfg.unitId,agentId:cfg.agentId,deviceEndpoint,
      profiles:Object.fromEntries(Object.entries(profiles).map(([id,p])=>[id,{components:p.parts}])),now:serverNow,conversationId:chat,isActive:active,
      onRefresh:()=>void work(()=>refresh()),onPair:()=>{pairBox.scrollIntoView({block:'start'});code.focus();},
      onSimulate:profile=>void work(()=>startSimulator(profile)),onTest:id=>void work(async()=>{const row=devices.find(r=>r.id===id);if(!row)throw new Error('Refresh and select this installation again.');await runTest(row);}),
      onDownload:id=>void work(()=>downloadDiagnostics(id)),onComponent:(id,part)=>{const card=[...cards.querySelectorAll('[data-device-id]')].find(e=>e.dataset.deviceId===id),target=card?.querySelector('[data-component-id="'+part+'"]');if(target){target.tabIndex=-1;target.scrollIntoView({block:'center'});target.focus({preventScroll:true});}}
    }):null;
    if(guide)section.insertBefore(section.lastElementChild,controls);
    function status(text,error=false){if(active()){message.textContent=text;message.dataset.error=String(error);}}
    async function http(url,body,{grant=null,keepalive=false,signal=controller.signal}={}){
      const own=url===ownerEndpoint;
      const headers={'Content-Type':'application/json',...(own?{'X-VP3-Working-Attention':cfg.pageBinding}:{})};
      if(grant?.credential)headers.Authorization='Bearer '+grant.credential;
      if(grant?.session_token)headers['X-VP3-Device-Session']=grant.session_token;
      const aborter=new AbortController(),abort=()=>aborter.abort();signal?.addEventListener('abort',abort,{once:true});
      const timer=setTimeout(abort,12000);
      try{
        const response=await fetch(url,{method:'POST',credentials:own?'same-origin':'omit',redirect:'error',keepalive,signal:aborter.signal,headers,
          body:JSON.stringify(own?{owner_id:Number(cfg.ownerId),csrf_token:cfg.csrf,...body}:{protocol,...body})});
        const text=await response.text();if(text.length>1048576)throw new Error('The device response is too large.');
        let result;try{result=JSON.parse(text);}catch{throw new Error('The device response could not be verified. Refresh before retrying.');}
        if(!response.ok||result.ok!==true){const error=new Error(result.error||'The device request was not completed.');error.code=result.code;error.status=response.status;throw error;}
        return result;
      }finally{clearTimeout(timer);signal?.removeEventListener('abort',abort);}
    }
    const owner=(action,data={})=>{if(!active())return Promise.reject(new Error('Your workspace changed. Reopen My hardware.'));return http(ownerEndpoint,{action,...data});};
    const device=(action,data={},grant=null,signal=controller.signal)=>http(deviceEndpoint,{action,...data},{grant,signal});
    if(cfg.product){
      section.replaceChildren();
      return window.VP3ProductDevicesV5.mount(section,{cfg,owner,device,active,controller,uuid,verifier,protocol,n,b,label,stamp,chat,
        end:(id,expected_revision)=>http(ownerEndpoint,{action:'revoke',id,expected_revision},{keepalive:true,signal:null})});
    }
    async function work(run){
      if(!active()||busy)return;busy=true;controls.inert=true;guide?.setBusy(true);
      try{await run();}catch(error){if(error.name!=='AbortError')status(error.message,true);}
      finally{busy=false;controls.inert=false;guide?.setBusy(false);}
    }
    async function runTest(row){
      const conversationId=chat();if(conversationId<1)throw new Error('Open a private Agent conversation before running the connection test.');
      const key=row.id+':'+cfg.agentId+':'+conversationId;
      let request=testRequests.get(key);
      if(!request||(request.confirmed&&request.commandId===row.connection_test?.id&&['acknowledged','expired','cancelled'].includes(row.connection_test?.state))){request={id:uuid(),commandId:null,confirmed:false};testRequests.set(key,request);}
      // Preserve uncertain intent even when the cached row still shows an
      // older acknowledgement. Retrying must never enqueue a second test.
      guide?.testIntent(row.id,{state:'sending',commandId:request.commandId,conversationId});
      try{
      const result=await owner('test',{id:row.id,request_id:request.id,agent_id:Number(cfg.agentId),conversation_id:conversationId});
      if(result.device?.id!==row.id||result.device.installation_id!==row.installation_id||typeof result.device.connection_test?.id!=='string')throw new Error('The test response did not match this installation. Refresh before retrying.');
      request.commandId=result.device.connection_test?.id||null;request.confirmed=true;
      guide?.testIntent(row.id,{state:'waiting',commandId:request.commandId,conversationId});
      status('Test message sent. Waiting for this device to acknowledge it.');await refresh();
      }catch(error){guide?.testIntent(row.id,{state:request.confirmed?'waiting':'unknown',commandId:request.confirmed?request.commandId:null,conversationId});throw error;}
    }
    async function downloadDiagnostics(id){
      try{
      const selected=guide?.selected();if(!id||id!==selected)throw new Error('Select this installation again.');
      const first=await owner('list',{unit_id:cfg.unitId});
      const row=first.devices?.find(row=>row.id===id&&row.owned_unit_id===cfg.unitId);
      if(first.available!==true||!row)throw new Error('Current diagnostics are unavailable. Refresh this kit.');
      const log=await owner('events',{id});
      const latest=await owner('list',{unit_id:cfg.unitId});
      if(!active()||guide.selected()!==selected)throw new Error('The selected installation changed. Download again after reviewing it.');
      const final=latest.devices?.find(candidate=>candidate.id===id&&candidate.installation_id===row.installation_id&&candidate.owned_unit_id===cfg.unitId);
      if(latest.available!==true||!final||!Number.isFinite(Date.parse(latest.server_time)))throw new Error('Current diagnostics are unavailable. Refresh this kit.');
      const report=window.VP3KitGuideV1.supportReport(latest,{...guide.exportScope(),now:Date.parse(latest.server_time)},log.events);
      if(!active()||guide.selected()!==selected)return;
      const href=URL.createObjectURL(new Blob([JSON.stringify(report,null,2)+'\n'],{type:'application/json'})),a=n('a');
      a.href=href;a.download='VP3-kit-diagnostics-'+cfg.unitId+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(href),0);
      status('Kit diagnostics downloaded. Credentials, pairing codes, local ports and private Chat text are excluded.');
      }catch(error){guide?.update({available:false});throw error;}
    }
    function fresh(row){const at=Date.parse(row.last_contact||'');return row.state==='connected'&&Number.isFinite(at)&&serverNow()-at<=91000;}
    function renderCards(){
      if(!active())return;
      const focus=document.activeElement,focusCard=focus?.closest('[data-device-id]'),focusId=focusCard?.dataset.deviceId,focusName=focusCard?focus.textContent:null;
      cards.replaceChildren();
      if(!devices.length){cards.append(n('p','No device is paired yet. Pair your kit below, or try a clearly labeled simulator while waiting for hardware.','vho-note'));return;}
      for(const row of devices){
        const card=n('article',undefined,'vho-card vkd-device');card.dataset.deviceId=row.id;card.dataset.deviceKind=row.kind;
        const online=fresh(row),state=row.state==='connected'&&!online?'offline':row.state;
        card.dataset.connectionState=state;
        const badge=n('span',row.kind==='simulated'?'Simulated device':'Physical device connection','vho-badge'+(row.kind==='simulated'?' simulated':''));
        card.append(badge,n('h4',row.name));
        const line=n('p',undefined,'vkd-state');line.append(n('span','',online?'vkd-dot live':'vkd-dot'),n('strong',words(state)));card.append(line);
        card.append(n('p',row.profile_label,'vho-muted'),n('p','Last contact: '+stamp(row.last_contact),'vho-reference'));
        if(row.report_source==='usb_driver')card.append(n('p','HomeServer USB driver report · Board link: '+row.board_link+'. Connection tests acknowledge gateway delivery; physical sound, image quality and wiring remain unverified.','vho-note'));
        if(row.kind==='simulated')card.append(n('p','Software simulation · no physical microphone, speaker or camera is being tested.','vho-note'));
        const list=n('dl',undefined,'vkd-components');
        for(const part of row.components||[]){
          const current=online&&part.fresh&&serverNow()-Date.parse(row.last_report||'')<=91000;
          const state=current?part.state:'unknown';const text=state==='ready'?(row.kind==='simulated'?'Simulated ready':'Reported ready'):words(state);
          const dt=n('dt',words(part.id)),dd=n('dd',text);dd.dataset.componentId=part.id;dd.dataset.componentState=state;
          if(current&&part.error_code)dd.append(n('span',' · '+part.error_code,'vho-reference'));
          const metrics=Object.entries(current?part.measurements||{}:{});
          for(const [key,value]of metrics)dd.append(n('span',' · '+words(key)+': '+String(value),'vho-reference'));
          list.append(dt,dd);
        }card.append(list);
        if(row.firmware_reported)card.append(n('p','Reported firmware '+row.firmware_reported+' · SDK '+row.sdk_reported,'vho-reference'));
        const test=row.connection_test;let testText='Connection test: not run';
        if(test){testText=test.state==='acknowledged'?(online&&test.current_session?'Connection test passed':'Previous connection test passed · current connection unverified'):
          ['queued','delivered'].includes(test.state)?'Waiting for the device acknowledgement…':'Connection test: '+words(test.state);}
        const receipt=n('p',testText,'vkd-test');receipt.dataset.connectionTest=test?.state==='acknowledged'&&(!online||!test.current_session)?'previous':test?.state||'not_run';card.append(receipt);
        const actions=n('div',undefined,'vho-actions');
        const testButton=b('Test connection',()=>void work(()=>runTest(row)),true);
        testButton.disabled=!online||['queued','delivered'].includes(test?.state);actions.append(testButton);
        const sim=simulators.get(row.id);
        if(sim?.running){
          actions.append(b('Stop simulator',()=>void work(()=>stopSimulator(sim,true))));
          actions.append(b(sim.fault?'Restore simulated speaker':'Simulate speaker error',()=>{sim.fault=!sim.fault;sim.needsReport=true;status('Simulation change queued for the next authenticated component report.');}));
        }
        else if(row.state==='suspended')actions.append(b('Resume connection',()=>void work(async()=>{await owner('resume',{id:row.id,expected_revision:row.revision});status('Connection resumed. Reconnect the device to open a fresh session.');await refresh();})));
        else if(row.state!=='revoked')actions.append(b('Suspend connection',()=>void work(async()=>{await owner('suspend',{id:row.id,expected_revision:row.revision});const s=simulators.get(row.id);if(s)stopLocal(s);status('Connection suspended. Its session and queued tests were invalidated.');await refresh();})));
        if(row.state!=='revoked'){
          actions.append(b('Permissions',()=>renderPermissions(row)));
          actions.append(b('Revoke connection',()=>void work(async()=>{await owner('revoke',{id:row.id,expected_revision:row.revision});const s=simulators.get(row.id);if(s)stopLocal(s);status('Connection revoked. Old credentials cannot reconnect.');await refresh();})));
        }
        actions.append(b('Recent diagnostics',()=>void work(async()=>{const result=await owner('events',{id:row.id});const log=n('ol',undefined,'vho-events');for(const event of result.events||[])log.append(n('li',event.summary+' · '+new Date(Number(event.received_at)*1000).toLocaleString()));if(!log.children.length)log.append(n('li','No device diagnostics received.'));card.querySelector('[data-device-log]')?.remove();log.dataset.deviceLog='1';card.append(log);})));card.append(actions);cards.append(card);
      }
      if(focusId&&focusName){const card=[...cards.querySelectorAll('[data-device-id]')].find(e=>e.dataset.deviceId===focusId);[...card?.querySelectorAll('button')||[]].find(e=>e.textContent===focusName)?.focus({preventScroll:true});}
    }
    function renderPermissions(row){
      settings.replaceChildren(n('h4','Permissions for '+row.name));settings.hidden=false;const inputs={};
      for(const [key,text]of Object.entries(permissionLabels)){const check=n('input');check.type='checkbox';check.checked=row.permissions?.[key]===true;inputs[key]=check;const wrap=label(text,check);wrap.classList.add('vkd-checkbox');settings.append(wrap);}
      settings.append(n('p','Camera capture, microphone capture and physical actions are unavailable through this connection test API.','vho-muted'));
      settings.append(b('Save permissions',()=>void work(async()=>{await owner('permissions',{id:row.id,expected_revision:row.revision,permissions:Object.fromEntries(Object.entries(inputs).map(([key,el])=>[key,el.checked]))});const sim=simulators.get(row.id);if(sim)stopLocal(sim);settings.hidden=true;status('Permissions saved. The device must reconnect under the new policy.');await refresh();})),b('Close permissions',()=>{settings.hidden=true;}));
    }
    async function refresh(){
      if(!active()||refreshing)return;refreshing=true;const revision=++epoch;
      try{
        const result=await owner('list',cfg.unitId?{unit_id:cfg.unitId}:{});
        if(result.available!==true||!Array.isArray(result.devices)||!Array.isArray(result.units)||!Number.isFinite(Date.parse(result.server_time)))throw new Error('Current device status is unavailable.');
        if(!active()||revision!==epoch)return;devices=result.devices||[];units=result.units||[];lastRefresh=performance.now();serverEpoch=Date.parse(result.server_time);serverMono=performance.now();renderCards();
        guide?.update(result);
        // Refresh only the already active, exact conversation through canonical Chat.
        // The saved receipt is the authority; never synthesize a local success bubble.
        const continuity=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
        if(devices.some(r=>r.connection_test?.state==='acknowledged'&&Number(r.connection_test.conversation_id)===chat()
            &&Number(r.connection_test.agent_id)===Number(cfg.agentId))&&Number(continuity?.agentId?.())===Number(cfg.agentId))
          void continuity?.syncConversation?.(chat())?.catch(()=>{});
        pairBox.inert=false;for(const [profile,button]of simButtons)button.disabled=Boolean(cfg.unitId)&&!units.some(u=>u.id===cfg.unitId&&u.profile===profile);
        for(const sim of simulators.values()){const row=devices.find(d=>d.id===sim.id);if(sim.running&&row&&['revoked','suspended','disabled'].includes(row.state))stopLocal(sim);}
        if(!review)status('Connection status comes from this device’s authenticated contact. Component readiness is reported separately.');
      }catch(error){
        if(active()&&revision===epoch){devices=[];guide?.update({available:false});cards.replaceChildren(n('p',error.message,'vho-note warning'));status('Current device status is unavailable. Refresh to verify the connection.',true);pairBox.inert=true;for(const button of simButtons.values())button.disabled=true;for(const sim of simulators.values())stopLocal(sim);}
        throw error;
      }finally{refreshing=false;}
    }
    function stopLocal(sim){sim.running=false;clearTimeout(sim.timer);sim.controller.abort();}
    async function stopSimulator(sim,suspend){
      stopLocal(sim);const row=devices.find(d=>d.id===sim.id);
      if(suspend&&row&&row.state!=='revoked')await owner('suspend',{id:row.id,expected_revision:row.revision});
      simulators.delete(sim.id);status('Simulator stopped. Its connection is suspended.');await refresh();
    }
    async function startSimulator(profile){
      const sim={running:true,controller:new AbortController(),timer:null,started:performance.now(),lastHeartbeat:0,sequence:1,id:null,grant:null,fault:false,needsReport:false};
      const ensure=()=>{if(!active()||!sim.running)throw new DOMException('Simulation stopped','AbortError');};
      const call=async(action,data={},grant=null)=>{ensure();const result=await device(action,data,grant,sim.controller.signal);ensure();return result;};
      const send=async(type,payload={})=>{
        const message={protocol,message_id:uuid(),device_id:sim.grant.device_id,installation_id:sim.grant.installation_id,session_id:sim.grant.session_id,message_type:type,sequence:sim.sequence,timestamp:new Date(sim.serverEpoch+performance.now()-sim.serverMono).toISOString(),policy_revision:sim.grant.policy_revision,payload};
        const receipt=await call('event',{message},sim.grant);
        if(receipt.message_id!==message.message_id||receipt.sequence!==message.sequence)throw new Error('The simulator receipt did not match its request.');
        sim.sequence++;sim.lastHeartbeat=performance.now();return receipt;
      };
      try{
        status('Starting a simulated '+profiles[profile].label+' through the real device API…');const secret=verifier();
        const pairing=await call('pair_start',{verifier:secret,profile,kind:'simulated'});
        ensure();const approved=await owner('pair_approve',{code:pairing.code,pairing_id:pairing.pairing_id,profile,kind:'simulated',name:profiles[profile].label+' simulation',unit_id:cfg.unitId||null});ensure();
        sim.id=approved.device.id;simulators.set(sim.id,sim);
        sim.grant=await call('pair_exchange',{pairing_id:pairing.pairing_id,verifier:secret,request_id:uuid()});
        const session=await call('open',{device_id:sim.grant.device_id,installation_id:sim.grant.installation_id,boot_id:uuid(),request_id:uuid(),policy_revision:sim.grant.policy_revision},sim.grant);
        sim.grant={...sim.grant,...session};sim.sequence=session.next_sequence;sim.serverEpoch=Date.parse(session.server_time);sim.serverMono=performance.now();
        const report=()=>({firmware_version:'simulated',sdk_version:'vp3-device-simulator-1',source:'simulation',board_link:'unverified',components:Object.fromEntries(profiles[profile].parts.map(id=>[id,{state:id==='power'?'unknown':id==='speaker'&&sim.fault?'error':'ready',...(id==='controller'?{measurements:{uptime_seconds:Math.floor((performance.now()-sim.started)/1000)}}:{}),...(id==='speaker'&&sim.fault?{error_code:'simulated_codec_error'}:{})}]))});
        await send('device.state.report',report());await refresh();
        guide?.select(sim.id);
        status('Simulated device connected. Choose Test connection to send a real message and receive its acknowledgement in Chat.');
        const pump=async()=>{
          if(!active()||!sim.running)return;
          try{
            if(performance.now()-sim.lastHeartbeat>=25000||sim.needsReport){await send('device.state.report',report());sim.needsReport=false;await refresh();}
            const result=await call('poll',{device_id:sim.grant.device_id,session_id:sim.grant.session_id,policy_revision:sim.grant.policy_revision},sim.grant);
            for(const command of result.commands||[]){
              if(command.type!=='announcement.deliver'||typeof command.id!=='string'||typeof command.nonce!=='string')throw new Error('The simulator received an unsupported command.');
              await send('announcement.acknowledge',{command_id:command.id,nonce:command.nonce,result:'received'});
            }
            if(result.commands?.length)await refresh();
            if(active()&&sim.running)sim.timer=setTimeout(pump,3000);
          }catch(error){stopLocal(sim);if(active()&&error.name!=='AbortError'){status('Simulator paused: '+error.message,true);void refresh().catch(()=>{});}}
        };
        sim.timer=setTimeout(pump,500);
      }catch(error){stopLocal(sim);if(sim.id)simulators.delete(sim.id);throw error;}
    }
    controls.append(b('Refresh connections',()=>void work(()=>refresh())));
    for(const [profile,p]of Object.entries(profiles)){const button=b('Start simulated '+p.label,()=>void work(()=>startSimulator(profile)));controls.append(button);simButtons.set(profile,button);}
    controls.append(n('p','Simulators use the real pairing and reporting API. They run in this view and never access your camera or microphone.','vho-reference'));
    pairBox.append(n('h4','Pair a device'));
    const code=n('input');code.maxLength=14;code.autocomplete='off';code.placeholder='ABCD-EFGH-JKLM';
    const name=n('input');name.maxLength=80;name.value='My kit';const unit=n('select');
    const reviewText=n('p','Enter the code shown by the device or its HomeServer gateway.','vho-muted');
    const approve=b('Approve pairing',()=>void work(async()=>{
      if(!review)throw new Error('Review the pairing code first.');
      const result=await owner('pair_approve',{code:code.value,pairing_id:review.id,profile:review.profile,kind:review.kind,name:name.value.trim(),unit_id:unit.value||null});review=null;approve.disabled=true;code.value='';reviewText.textContent='Pairing approved. Waiting for this device to prove its verifier and connect.';await refresh();guide?.select(result.device.id);
    }),true);approve.disabled=true;
    code.addEventListener('input',()=>{review=null;approve.disabled=true;});
    pairBox.append(label('Device pairing code',code),b('Review pairing code',()=>void work(async()=>{
      const requestedCode=code.value.trim(),result=await owner('pair_review',{code:requestedCode});
      if(code.value.trim()!==requestedCode)throw new Error('The pairing code changed. Review it again.');
      review=result.pairing;reviewText.textContent=(review.kind==='simulated'?'Simulated device':'Physical device')+' · '+(profiles[review.profile]?.label||review.profile)+' · expires '+stamp(review.expires_at);
      unit.replaceChildren();if(review.kind==='simulated'&&!cfg.unitId)unit.add(new Option('Standalone simulator · no purchase record',''));
      for(const item of units.filter(u=>u.profile===review.profile&&(!cfg.unitId||u.id===cfg.unitId)))unit.add(new Option(item.name+' · '+item.id.slice(-8),item.id));
      if(cfg.unitId){unit.value=cfg.unitId;unit.disabled=true;}approve.disabled=(review.kind==='physical'||Boolean(cfg.unitId))&&!unit.value;
      if(cfg.unitId&&!unit.value)reviewText.textContent+=' · This code does not match the selected purchased kit.';
    })),reviewText,label('Connection name',name),label('Purchased kit',unit),approve);
    unit.addEventListener('change',()=>{approve.disabled=!review||(review.kind==='physical'||Boolean(cfg.unitId))&&!unit.value;});
    pairBox.append(n('p','A connected controller confirms the connection. Speaker sound, microphone quality, camera images and electrical behavior need their own tests.','vho-reference'));
    const timer=setInterval(()=>{if(!active())return;guide?.tick();if(performance.now()-lastRefresh>=12000&&!busy&&!refreshing)void refresh().catch(()=>{});else if(devices.some(r=>r.state==='connected'&&!fresh(r)&&cards.querySelector('[data-device-id="'+r.id+'"][data-connection-state="connected"]')))renderCards();},1000);
    void refresh().catch(()=>{});
    return {openGuide(){guide?.open();},dispose(){
      if(disposed)return;
      for(const sim of simulators.values()){
        stopLocal(sim);const row=devices.find(d=>d.id===sim.id);
        if(row&&!['revoked','suspended'].includes(row.state)&&cfg.isActive())void http(ownerEndpoint,{action:'suspend',id:row.id,expected_revision:row.revision},{keepalive:true,signal:null}).catch(()=>{});
      }
      simulators.clear();disposed=true;guide?.dispose();testRequests.clear();epoch++;clearInterval(timer);controller.abort();
    }};
  }
  window.VP3KitConnectionsV1=Object.freeze({mount});
})();
