(() => {
  'use strict';
  const states=new Set(['unknown','ready','unavailable','error']);
  const names={controller:'Controller',microphone:'Microphone',speaker:'Speaker',power:'Power',display:'Display',touch:'Touch',camera:'Camera'};
  const metricRanges={controller:{uptime_seconds:[0,2147483647],free_heap_bytes:[0,1073741824]},power:{supply_mv:[0,30000],battery_percent:[0,100]}};
  const current=(value,now)=>{const at=typeof value==='string'?Date.parse(value):NaN;return Number.isFinite(at)&&at<=now&&now-at<=90000;};
  const numericId=value=>((typeof value==='number'&&Number.isSafeInteger(value))||(typeof value==='string'&&/^(?:0|[1-9][0-9]*)$/.test(value)))&&Number.isSafeInteger(Number(value))?Number(value):NaN;
  const safe=value=>typeof value==='string'?value.slice(0,500).replace(/(?:vp3kit_|vp3sess_)[a-z0-9_-]+|\bBearer\s+\S+|\b[0-9a-f]{64}\b/gi,'[redacted]'):null;
  const stamp=value=>{const at=Date.parse(value||'');return Number.isFinite(at)?new Date(at).toISOString():null;};
  function project(snapshot,scope){
    const unavailable={available:false,unit:null,devices:[],row:null,parts:[],steps:[],summary:'Current kit status is unavailable. Refresh to verify it.',canTest:false};
    if(snapshot?.available!==true||!Array.isArray(snapshot.units)||!Array.isArray(snapshot.devices)||!Number.isFinite(scope.now))return unavailable;
    const unit=snapshot.units.find(row=>row&&row.id===scope.unitId&&Object.hasOwn(scope.profiles,row.profile)&&Array.isArray(scope.profiles[row.profile].components));
    if(!unit)return {...unavailable,available:true,summary:'Guided connection is available for supported purchased kits. Your installation record is unchanged.'};
    const devices=snapshot.devices.filter(row=>row&&typeof row.id==='string'&&typeof row.installation_id==='string'&&row.owned_unit_id===unit.id&&row.profile===unit.profile&&['physical','simulated'].includes(row.kind));
    const row=devices.find(row=>row.id===scope.deviceId)||null;
    const online=Boolean(row&&row.state==='connected'&&row.permissions?.['device.connect']===true&&current(row.last_contact,scope.now));
    const report=Boolean(online&&row.permissions?.['device.state.report']===true&&current(row.last_report,scope.now));
    const simulated=row?.kind==='simulated';
    const parts=(scope.profiles[unit.profile].components||[]).map(id=>{
      const part=(Array.isArray(row?.components)?row.components:[]).find(part=>part?.id===id),fresh=report&&part?.fresh===true,ranges=metricRanges[id]||{};
      return {id,state:fresh&&states.has(part.state)?part.state:'unknown',fresh,
        error_code:fresh?safe(part?.error_code):null,measurements:fresh?Object.fromEntries(Object.entries(part?.measurements||{}).filter(([key,value])=>ranges[key]&&Number.isInteger(value)&&value>=ranges[key][0]&&value<=ranges[key][1])):{}};
    });
    const faults=parts.filter(part=>['error','unavailable'].includes(part.state));
    const unknown=parts.filter(part=>part.id!=='power'&&part.state==='unknown');
    const board=report&&(simulated?row.report_source==='simulation':row.report_source==='usb_driver'&&row.board_link==='connected');
    const test=row?.connection_test;
    const sameChat=test&&numericId(test.agent_id)===numericId(scope.agentId)&&numericId(test.conversation_id)===numericId(scope.conversationId);
    const intent=scope.testIntent;
    const passed=online&&test?.state==='acknowledged'&&test.current_session===true&&sameChat&&(!intent||intent.commandId===test.id);
    const uncertain=intent?.state==='unknown';
    const terminal=test&&(['acknowledged','expired','cancelled'].includes(test.state)||(['queued','delivered'].includes(test.state)&&numericId(test.expires_at)*1000<=scope.now));
    const pending=intent?.state==='sending'||(!terminal&&(Boolean(!passed&&intent&&!uncertain)||(test&&['queued','delivered'].includes(test.state)&&numericId(test.expires_at)*1000>scope.now)));
    const step=(id,label,state,detail)=>({id,label,state,detail});
    const steps=[step('kit','Your purchased kit','complete',unit.name+' · '+unit.id.slice(-8)),
      step('pair','Pair this installation',row?(['revoked','suspended','disabled'].includes(row.state)?'attention':'complete'):'waiting',row?((simulated?'Simulation':'Kit gateway')+' · '+row.installation_id.slice(-8)):'Start a simulator, or approve your reader’s pairing code below.'),
      step('link',simulated?'Simulation connection':'Gateway & USB board',board?'complete':online?'attention':'waiting',
        board?(simulated?'The simulator is reporting through the real VP3 service.':'The gateway reports a responding USB board; physical function is unverified.'):
        online?(row.board_link==='disconnected'?'VP3 can reach the gateway, but the USB board is unavailable. Check the selected port and reconnect explicitly.':'Gateway contact is current. A fresh USB board report is still needed.'):
        row?(['revoked','suspended','disabled'].includes(row.state)?'Connection '+row.state+'. Use the owner controls below, then reconnect under the approved policy.':'Waiting for current gateway contact. Start the reader and refresh; a saved pairing alone does not prove it is online.'):'Waiting for pairing.'),
      step('parts','Component reports',report&&!faults.length&&!unknown.length?'complete':report?'attention':'waiting',
        report?(faults.length?faults.map(p=>names[p.id]).join(', ')+' needs attention.':unknown.length?'Some components have no readiness report.':'Driver readiness reports received. Power may remain unmeasured.'):row&&row.permissions?.['device.state.report']!==true?'Component readiness sharing is off. Review Permissions below and reconnect.':'Waiting for a fresh component report. A gateway heartbeat cannot keep old readings current.'),
      step('test','VP3 round trip',passed?'complete':uncertain?'attention':pending?'waiting':'action',passed?'Gateway delivery acknowledged in this private Agent conversation.':uncertain?'The test response was not confirmed. Retry checks the same request and does not enqueue a second test.':pending?'Waiting for the device acknowledgement; do not send another test.':test?.state==='acknowledged'?'The previous receipt is for another session or conversation. Run a fresh test here.':'Send one connection test and wait for its saved private Chat receipt.')];
    const summary=!row?'Ready to pair this kit':!online?'Waiting for a current connection':!report?'Waiting for fresh component reports':!board?(row.board_link==='disconnected'?'Gateway connected · USB board unavailable':'Gateway connected · board report unverified'):
      faults.length||unknown.length?'Component reports need attention':uncertain?'Connection test outcome unconfirmed · retry safely':!passed?'Ready for the VP3 round-trip test':
      simulated?'Simulation connection checked · physical tests pending':'Connection checked · physical tests pending';
    return {available:true,unit,devices,row,parts,steps,summary,online,report,board,simulated,passed,
      canTest:online&&(!pending||uncertain)&&Number(scope.conversationId)>0&&row.permissions?.['announcement.receive']===true&&row.permissions?.['announcement.acknowledge']===true};
  }
  function readerCommand(endpoint,profile,port){
    if(!['audio-starter-v1','screen-camera-starter-v1'].includes(profile)||typeof port!=='string'||!/^(?:COM[1-9][0-9]{0,2}|\/dev\/(?:tty(?:USB|ACM|S)[0-9]+|cu\.(?:usbserial|usbmodem|wchusbserial)[A-Za-z0-9_.-]{1,60}|serial\/by-id\/[A-Za-z0-9_:.-]{1,100}))$/.test(port.trim()))return null;
    let url;try{url=new URL(endpoint);}catch{return null;}
    if(url.protocol!=='https:'||url.username||url.password||url.search||url.hash||!url.pathname.endsWith('/api/device-link-v1.php'))return null;
    const quote=value=>"'"+value.replaceAll("'","''")+"'";
    return 'python tools/connected-devices/diagnose.py '+quote(url.href)+' --profile '+quote(profile)+' --port '+quote(port.trim());
  }
  function supportReport(snapshot,scope,events){
    const view=project(snapshot,scope);if(!view.available||!view.unit||!view.row)throw new Error('Refresh this kit before downloading diagnostics.');
    const row=view.row;
    return {schema:'vp3.kit.check.report.v1',generated_at:new Date(scope.now).toISOString(),
      kit:{id:safe(view.unit.id),name:safe(view.unit.name),profile:view.unit.profile},
      connection:{device_id:safe(row.id),installation_id:safe(row.installation_id),name:safe(row.name),kind:row.kind,state:safe(row.state),
        source:view.report?safe(row.report_source):null,board_link:view.report?safe(row.board_link):'unverified',
        last_contact:stamp(row.last_contact),last_report:stamp(row.last_report),firmware:view.report?safe(row.firmware_reported):null,sdk:view.report?safe(row.sdk_reported):null,
        components:view.parts,private_chat_test:{state:safe(row.connection_test?.state),current_conversation_passed:view.passed===true}},
      steps:view.steps.map(({id,state})=>({id,state})),
      recent_events:(Array.isArray(events)?events:[]).filter(event=>event&&typeof event==='object').slice(0,25).map(event=>({type:safe(event.event_type),summary:safe(event.summary),received_at:Number.isFinite(numericId(event.received_at))?numericId(event.received_at):null})),
      physical_acceptance:'pending',limitations:['Driver initialization and gateway delivery do not verify sound, touch, images, wiring or power.','Simulation does not verify physical hardware.','No credentials, pairing codes, local serial port, private Chat text or raw device payloads are included.']};
  }
  const n=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(cls)e.className=cls;return e;};
  const button=(text,run)=>{const e=n('button',text,'vho-button');e.type='button';e.addEventListener('click',run);return e;};
  function mount(parent,cfg){
    const box=n('details',undefined,'vho-card vkg-guide');box.open=true;box.dataset.kitGuide='1';box.append(n('summary','Connect & Check Kit'));parent.append(box);
    const intro=n('p','Follow this kit’s connection progress. Physical checks remain pending until you have the hardware.','vho-muted');
    const choice=n('select');choice.setAttribute('aria-label','Guided installation');const choiceLabel=n('label',undefined,'vho-label');choiceLabel.append(n('span','Installation for this kit'),choice);
    const heading=n('p','Loading kit status…','vkg-summary');heading.setAttribute('role','status');heading.setAttribute('aria-live','polite');
    const reportAge=n('p',undefined,'vho-reference'),progress=n('ol',undefined,'vkg-progress'),parts=n('div',undefined,'vkg-parts'),actions=n('div',undefined,'vho-actions');
    const refresh=button('Refresh kit status',()=>cfg.onRefresh()),pair=button('Enter pairing code',()=>cfg.onPair()),simulate=button('Try with simulator',()=>cfg.onSimulate(view.unit.profile)),
      test=button('Check VP3 round trip',()=>cfg.onTest(selected)),download=button('Download kit diagnostics',()=>cfg.onDownload(selected));
    actions.append(refresh,pair,simulate,test,download);
    const physical=n('p','Physical tests pending · no microphone recording, speaker playback, camera capture or electrical test is started by this flow.','vho-note');physical.dataset.physicalAcceptance='pending';
    const setup=n('details',undefined,'vkg-reader');setup.append(n('summary','Connect your USB kit'));
    setup.append(n('p','Start the HomeServer USB reader, close other bench tools using that port, then enter its pairing code below. Reconnect only after reviewing the same selected port.','vho-muted'));
    const link=n('a','Get the HomeServer reader and setup instructions','vho-button');link.href='https://github.com/davemt74-lang/otro/blob/main/docs/CONNECTED-DEVICES-SDK.md';link.target='_blank';link.rel='noopener noreferrer';setup.append(link);
    const port=n('input');port.setAttribute('aria-label','Your local serial port');port.placeholder='COM7 or /dev/ttyUSB0';port.autocomplete='off';port.maxLength=160;
    const portLabel=n('label',undefined,'vho-label');portLabel.append(n('span','Your local serial port · chosen on the HomeServer'),port);
    const command=n('textarea');command.readOnly=true;command.rows=3;command.setAttribute('aria-label','HomeServer reader command');const commandLabel=n('label',undefined,'vho-label');commandLabel.append(n('span','Reader command · run on your HomeServer'),command);
    const copy=button('Copy reader command',async()=>{if(!command.value)return;try{await navigator.clipboard.writeText(command.value);if(active())copy.textContent='Command copied';}catch{if(active()){command.focus();command.select();copy.textContent='Select and copy the command';}}});
    setup.append(portLabel,commandLabel,copy,n('p','Your port stays in this view and is excluded from downloaded diagnostics. The reader uses verified HTTPS and keeps credentials in memory.','vho-reference'));
    box.append(intro,choiceLabel,heading,reportAge,actions,progress,parts,physical,setup);
    let snapshot=null,selected='',view={unit:null},disposed=false,busy=false,signature='',choicesSignature='';const intents=new Map();
    const active=()=>!disposed&&box.isConnected&&cfg.isActive();
    const intentKey=(id,conversation)=>id+':'+cfg.agentId+':'+conversation;
    const scope=()=>({unitId:cfg.unitId,deviceId:selected,profiles:cfg.profiles,agentId:cfg.agentId,conversationId:cfg.conversationId(),now:cfg.now(),testIntent:intents.get(intentKey(selected,cfg.conversationId()))});
    function updateReaderCommand(){
      const url=new URL(cfg.deviceEndpoint,location.href),https=url.protocol==='https:';
      const value=view.unit?readerCommand(url.href,view.unit.profile,port.value)||'':'';if(command.value!==value)command.value=value;
      command.placeholder=https?'Enter your actual serial port to prepare the command.':'Open your production VP3 site over HTTPS to prepare the reader command.';copy.disabled=!command.value;
    }
    function render(){
      if(!active()){progress.replaceChildren();parts.replaceChildren();heading.textContent='Kit diagnostics closed';return;}
      let next=project(snapshot,scope());
      if(!selected&&next.devices.length===1){selected=next.devices[0].id;next=project(snapshot,scope());}
      if(selected&&!next.devices.some(row=>row.id===selected)&&next.available){selected='';next=project(snapshot,scope());}
      view=next;if(heading.textContent!==view.summary)heading.textContent=view.summary;box.dataset.guideState=!view.available?'unavailable':!view.row?'unpaired':view.passed&&view.board&&view.steps.find(s=>s.id==='parts').state==='complete'?'checked':'in_progress';
      const reported=stamp(view.row?.last_report);reportAge.textContent=reported?'Last component report: '+reported+' · '+Math.max(0,Math.floor((cfg.now()-Date.parse(reported))/1000))+' s ago'+(view.report?'':' · last known, not current'):'No component report received for this installation.';
      const options=JSON.stringify(view.devices.map(row=>[row.id,row.name,row.kind,row.installation_id]));
      if(options!==choicesSignature){choicesSignature=options;choice.replaceChildren(new Option('Choose an installation…',''),...view.devices.map(row=>new Option(row.name+' · '+(row.kind==='simulated'?'SIMULATION':'Kit gateway')+' · '+row.installation_id.slice(-8),row.id)));}
      choice.value=selected;choice.disabled=busy||!view.available||!view.devices.length;
      test.disabled=busy||!view.canTest;download.disabled=busy||!view.available||!view.row;
      pair.disabled=simulate.disabled=busy||!view.available||!view.unit;refresh.disabled=busy;
      setup.hidden=!view.unit;updateReaderCommand();
      const nextSignature=JSON.stringify([view.simulated,view.steps,view.parts.map(({id,state,fresh,error_code})=>({id,state,fresh,error_code}))]);if(nextSignature===signature)return;signature=nextSignature;
      const focusedPart=parts.contains(document.activeElement)?document.activeElement.dataset.guideComponent:null;
      progress.replaceChildren();for(const step of view.steps){const li=n('li');li.dataset.guideStep=step.id;li.dataset.stepState=step.state;li.append(n('strong',step.label),n('span',step.state==='complete'?'Checked':step.state==='attention'?'Needs attention':step.state==='action'?'Ready to check':'Waiting','vho-badge muted'),n('p',step.detail,'vho-muted'));progress.append(li);}
      parts.replaceChildren();if(view.simulated)parts.append(n('p','SIMULATION · every readiness value below is simulated.','vho-badge simulated'));
      for(const part of view.parts){const text=part.state==='ready'?(view.simulated?'Simulated ready':'Reported ready'):part.id==='power'&&part.state==='unknown'?'Unmeasured':part.state==='unknown'?'Unknown / stale':part.state;
        const item=button(names[part.id]+': '+text,()=>cfg.onComponent(selected,part.id));item.dataset.guideComponent=part.id;item.dataset.componentState=part.state;if(part.error_code)item.append(n('span',' · '+part.error_code));parts.append(item);}
      if(focusedPart)[...parts.querySelectorAll('[data-guide-component]')].find(e=>e.dataset.guideComponent===focusedPart)?.focus({preventScroll:true});
    }
    choice.addEventListener('change',()=>{selected=choice.value;render();});port.addEventListener('input',()=>{copy.textContent='Copy reader command';updateReaderCommand();});
    return {update(value){snapshot=value;render();},tick:render,setBusy(value){busy=value;render();},testIntent(id,value){intents.set(intentKey(id,value.conversationId),value);render();},select(id){selected=id;render();},selected:()=>selected,exportScope:scope,
      open(){box.open=true;box.scrollIntoView({block:'start'});choice.focus({preventScroll:true});},
      dispose(){disposed=true;selected='';snapshot=null;intents.clear();port.value=command.value='';box.remove();}};
  }
  window.VP3KitGuideV1=Object.freeze({project,supportReport,readerCommand,mount});
})();
