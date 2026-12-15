(() => {
  'use strict';
  function mount(root,{cfg,owner,device,active,controller,uuid,verifier,protocol,n,b,label,stamp,chat,end}){
    const item=cfg.product,scope={unit_id:cfg.unitId,label_id:item.dispatch.id},profile='manufactured-v5';
    const names={controller:'Controller',power:'Battery and power',pressure:'Pressure sensor',contact:'Contact sensor'};
    const row=(...nodes)=>{const r=n('div',undefined,'vho-actions');r.append(...nodes);return r;};
    const hint=text=>n('p',text,'vho-reference');
    const box=(title,open=false)=>{const x=n('details',undefined,'vho-details');x.open=open;x.append(n('summary',title));return x;};
    const check=(target,text,value=false)=>{
      const x=n('input');x.type='checkbox';x.checked=value;
      const wrap=label(text,x);wrap.classList.add('vkd-checkbox');target.append(wrap);return x;
    };
    const title=n('h3','Connected hardware'),status=n('p','Checking this registration…','vho-status');
    status.setAttribute('role','status');
    const body=n('div'),live=n('div'),history=box('Connection and maintenance history'),log=n('ol',undefined,'vho-events');
    const activity=n('p',undefined,'vho-reference'),maintenance=n('input');maintenance.maxLength=240;
    const message=(text,error=false)=>{status.textContent=text;status.dataset.error=String(error);};
    root.classList.add('vp5-product');root.dataset.productMonitor=scope.unit_id;
    let data,sim,model,deviceView,selected='controller',layoutKey='',busy=false,disposed=false,updated=0,visibleRows=8;
    let due=0,knownEvent=null;
    const current=()=>!disposed&&active();
    const wrap=async job=>{
      if(!current()||busy)return;
      busy=true;root.setAttribute('aria-busy','true');
      try{await job();}
      catch(e){
        if(current()){
          message(e.name==='AbortError'?'No response. Refresh diagnostics to check the device.':e.message,true);
          if([401,403,404,419].includes(e.status)){clearView();stop();data=null;}
        }
      }finally{busy=false;root.removeAttribute('aria-busy');}
    };
    const button=(text,job,primary=false)=>b(text,()=>void wrap(job),primary);
    root.append(row(title,button('Refresh diagnostics',()=>refresh(true))),status,body);
    const record=button('Save maintenance',async()=>{
      if(!maintenance.value.trim())throw new Error('Enter a maintenance note first.');
      await owner('product_maintenance',{...scope,expected_revision:data.profile.revision,note:maintenance.value.trim()});
      maintenance.value='';await refresh();message('Maintenance saved.');history.open=true;
    });
    const more=b('Show older entries',()=>{visibleRows+=12;showHistory();});
    history.append(label('Maintenance note',maintenance),record,log,more);
    function showHistory(){
      const latest=data.history[0];
      activity.textContent=latest?latest.summary:'No connection events yet.';
      log.replaceChildren();
      for(const entry of data.history.slice(0,visibleRows)){
        const li=n('li');
        li.append(n('strong',entry.summary),n('div',entry.serial+' · '+entry.kind+' · '+stamp(entry.created_epoch*1000),'vho-event-meta'));
        log.append(li);
      }
      more.hidden=data.history.length<=visibleRows;
      if(latest?.event_type==='alert'&&knownEvent!==null&&knownEvent!==latest.created_epoch+'|'+latest.summary){
        const continuity=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
        if(chat()>0&&Number(continuity?.agentId?.())===Number(cfg.agentId))void continuity?.syncConversation?.(chat())?.catch(()=>{});
      }
      knownEvent=latest?latest.created_epoch+'|'+latest.summary:'';
    }
    function editor(){
      const p=data.profile,section=box(p.revision?'Edit device profile':'Create a device profile',!p.revision);
      const name=n('input');name.value=p.name||(item.name||'My device').slice(0,64);name.maxLength=64;
      section.append(label('Device name',name),hint('Controller status and firmware are included. Select only components this product supports.'));
      const parts={};
      for(const id of ['power','pressure','contact']){
        parts[id]=check(section,names[id],p.parts.includes(id));parts[id].disabled=Boolean(data.device);
      }
      if(data.device)section.append(hint('Disconnect to change components. You can turn alerts off at any time.'));
      else section.append(b('Use welcome mat profile',()=>{name.value='Welcome mat';parts.power.checked=parts.pressure.checked=true;parts.contact.checked=false;}));
      const alerts=check(section,'Post steps, contact openings and faults to my Main Feed',p.alerts);
      const phone=n('select');phone.add(new Option('No phone updates',''));
      for(const target of data.phones)phone.add(new Option(target.name,target.key));
      phone.value=p.phone;phone.disabled=!alerts.checked;
      alerts.onchange=()=>{phone.disabled=!alerts.checked;if(!alerts.checked)phone.value='';};
      section.append(label('Also notify an owner phone',phone));
      if(!data.phones.length)section.append(hint('Enable updates on an approved owner phone to list it here.'));
      if(p.phone&&!phone.value)section.append(hint('Phone permissions changed. Select an eligible phone again.'));
      section.append(hint('Simulations can post real alerts. Phone updates follow the phone’s sharing and notification settings.'));
      const save=button('Save device profile',async()=>{
        await owner('product_save',{...scope,expected_revision:p.revision,name:name.value.trim(),confirmed:true,
          parts:Object.keys(parts).filter(id=>parts[id].checked),alerts:alerts.checked,phone:alerts.checked?phone.value:''});
        await refresh();message('Profile saved for '+data.serial+'.');
      },true);
      section.append(row(save));return section;
    }
    const permit=()=>({...scope,profile,share_reports:true,profile_revision:data.profile.revision});
    function activation(){
      const panel=n('div',undefined,'vp5-activation');
      panel.append(n('h4','Connect '+data.serial),hint('You are sharing only '+data.profile.parts.map(id=>names[id]).join(', ')+'.'));
      const physical=box('Pair a physical device');
      const code=n('input');code.maxLength=14;code.autocomplete='off';code.placeholder='ABCD-EFGH-JKLM';
      const review=hint('Use a device running the manufactured-v5 profile with this serial. A successful connection does not verify the hardware.');
      let pending;
      const approve=button('Approve this device',async()=>{
        if(!pending||pending.code!==code.value.trim())throw new Error('Review the code again.');
        await owner('pair_approve',{...permit(),kind:'physical',pairing_id:pending.id,code:pending.code,name:data.profile.name});
        await refresh();message('Finish pairing on the device to start reporting.');
      },true);
      approve.disabled=true;
      code.oninput=()=>{pending=null;approve.disabled=true;};
      physical.append(label('Pairing code',code),row(button('Review code',async()=>{
        pending=null;approve.disabled=true;
        const value=code.value.trim(),r=(await owner('pair_review',{code:value})).pairing;
        if(value!==code.value.trim()||r.kind!=='physical'||r.profile!==profile)throw new Error('Use the pairing code for this physical product.');
        pending={id:r.id,code:value};approve.disabled=false;
        review.textContent='Physical device · '+data.serial+' · expires '+stamp(r.expires_at)+'. Approve only the code on your own device.';
      }),approve),review);
      panel.append(row(button('Start simulator',start,true)),hint('Uses the same device API. Closing this view ends the simulation.'),physical);
      return panel;
    }
    function stop(){if(sim){sim.running=false;sim=null;}}
    async function disconnect(d){
      stop();
      await owner('revoke',{id:d.id,expected_revision:d.revision});
      await refresh();message('Disconnected. The previous credential cannot reconnect. Alerts are off.');
    }
    async function start(){
      const secret=verifier();
      const pair=await device('pair_start',{profile,verifier:secret,kind:'simulated',serial:data.serial});
      const approval=await owner('pair_approve',{...permit(),code:pair.code,pairing_id:pair.pairing_id,kind:'simulated',name:data.profile.name});
      const s=sim={id:approval.device.id,revision:approval.device.revision,running:true,pressed:0,open:0,battery:86,firmware:0,fault:false};
      try{
        s.auth=await device('pair_exchange',{pairing_id:pair.pairing_id,verifier:secret,request_id:uuid()});
        s.revision++;
        const g=s.auth;
        Object.assign(g,await device('open',{device_id:g.device_id,installation_id:g.installation_id,policy_revision:g.policy_revision,boot_id:uuid(),request_id:uuid()},g));
        s.seq=g.next_sequence;s.clock=Date.parse(g.server_time);s.start=performance.now();
        await report(s);message('Simulation running. Every reading below is simulated.');
      }catch(e){
        stop();if(current()){await end(s.id,s.revision).catch(()=>{});await refresh();}
        throw e;
      }
    }
    async function report(s){
      if(!s?.running||s!==sim||!current())return;
      const g=s.auth,elapsed=performance.now()-s.start;
      const metrics={controller:{uptime_seconds:Math.floor(elapsed/1000)},pressure:{pressed:s.pressed},power:{battery_percent:s.battery},contact:{open:s.open}};
      const components={};
      for(const id of data.profile.parts)components[id]=id==='pressure'&&s.fault?{state:'error',error_code:'pressure_fault'}:{state:'ready',measurements:metrics[id]};
      const message={protocol,message_id:uuid(),device_id:g.device_id,installation_id:g.installation_id,session_id:g.session_id,
        policy_revision:g.policy_revision,sequence:s.seq,message_type:'device.state.report',timestamp:new Date(s.clock+elapsed).toISOString(),
        payload:{source:'simulation',board_link:'unverified',firmware_version:'sim-1.'+s.firmware,sdk_version:'vp3-product-simulator-5',components}};
      try{
        const r=await device('event',{message},g);
        if(r.sequence!==s.seq||r.message_id!==message.message_id)throw new Error('The report receipt did not match.');
        s.seq++;due=performance.now()+25000;
        await refresh();
      }catch(e){stop();layoutKey='';await refresh().catch(()=>{});throw e;}
    }
    function simulationControls(){
      const s=sim,controls=row();
      const change=(text,fn)=>controls.append(button(text,async()=>{if(s!==sim)return;fn();await report(s);}));
      if(data.profile.parts.includes('pressure')){
        change('Simulate step',()=>{s.fault=false;s.pressed=1;});
        change('Release pressure',()=>{s.fault=false;s.pressed=0;});
        change('Fail pressure sensor',()=>{s.fault=true;});
        change('Restore sensor',()=>{s.fault=false;s.pressed=0;});
      }
      if(data.profile.parts.includes('contact'))change('Toggle contact',()=>{s.open=1-s.open;});
      if(data.profile.parts.includes('power'))change('Toggle low battery',()=>{s.battery=s.battery===86?12:86;});
      change('Simulate firmware change',()=>{s.firmware++;});
      return controls;
    }
    const metrics=n('div',undefined,'vp5-metrics'),detail=n('p',undefined,'vp5-detail');
    const deviceStatus=n('div',undefined,'vp5-state'),advice=n('div',undefined,'vp5-advice');
    const summary=n('div',undefined,'vp5-summary');
    function inspect(id){
      selected=id;
      const part=deviceView?.components.find(c=>c.id===id);
      if(!part){detail.textContent='';return;}
      for(const el of metrics.children)el.setAttribute('aria-pressed',String(el.dataset.part===id));
      const readings=Object.entries(part.measurements||{}).map(([key,v])=>key.replaceAll('_',' ')+' '+v);
      detail.textContent=[names[id],part.state,part.error_code,...readings].filter(Boolean).join(' · ');
    }
    function monitor(){
      const scene=n('div',undefined,'vp5-model');
      const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
      svg.setAttribute('role','img');svg.setAttribute('aria-label','Rotatable device component schematic');
      scene.append(svg,row(b('Turn left',()=>model.turn(-.4)),b('Turn right',()=>model.turn(.4))));
      const readings=n('div');readings.append(deviceStatus,summary,metrics,detail,advice);
      const panels=n('div',undefined,'vp5-panels');panels.append(scene,readings);
      live.replaceChildren(panels);
      if(window.VP3HardwareExplorerV1)model=window.VP3HardwareExplorerV1.mount(scene,{product:true,onInspect:inspect});
      else scene.remove();
      const d=data.device;
      if(sim)live.append(n('h4','Simulator controls'),simulationControls());
      const controls=row(button(sim?'Stop simulator':'Revoke connection',()=>disconnect(d)));
      if(!sim&&d.state!=='pairing'){
        const suspended=d.state==='suspended';
        controls.append(button(suspended?'Resume connection':'Suspend connection',async()=>{
          await owner(suspended?'resume':'suspend',{id:d.id,expected_revision:d.revision});await refresh();
        }));
      }
      live.append(controls);
    }
    function paint(d,adviceText){
      deviceView=d;
      const kind=d.kind==='simulated'?'Simulation':'Device report';
      deviceStatus.textContent=kind+' · '+d.state;
      const power=d.components.find(c=>c.id==='power')?.measurements?.battery_percent;
      summary.replaceChildren(n('strong',(power===undefined?'Battery unknown':power+'% battery')+' · Firmware '+(d.firmware_reported||'unknown')),
        hint('Contact · '+stamp(d.last_contact)),hint('Report · '+stamp(d.last_report)));
      const focus=metrics.contains(document.activeElement)?document.activeElement.dataset.part:null;
      metrics.replaceChildren();
      for(const part of d.components){
        const x=b(names[part.id]+' · '+part.state,()=>model?model.inspect(part.id):inspect(part.id));
        x.dataset.part=part.id;x.dataset.state=part.state;metrics.append(x);
        if(focus===part.id)x.focus({preventScroll:true});
      }
      const service=root.parentElement?.querySelector('[data-device-service] [name=note]');
      advice.replaceChildren(n('strong','Hardware Specialist'));
      for(const text of adviceText)advice.append(n('p',text));
      if(service&&d.components.some(p=>['unavailable','error'].includes(p.state))){
        advice.append(b('Review service request',()=>{
          service.closest('details').open=true;service.focus();service.scrollIntoView({block:'center'});
        }));
      }
      const fault=d.components.find(c=>c.state==='error');
      if(!d.components.some(c=>c.id===selected))selected='controller';
      if(fault&&detail.dataset.fault!==fault.id)selected=fault.id;
      detail.dataset.fault=fault?.id||'';
      if(model){model.update(d);model.inspect(selected);}else inspect(selected);
    }
    function clearView(){
      model?.destroy();model=null;deviceView=null;layoutKey='';body.replaceChildren();
    }
    async function refresh(manual=false){
      let next;
      try{next=await owner('product_status',scope);}
      catch(error){
        if(current()){clearView();stop();data=null;}
        throw error;
      }
      if(!current())return;
      updated=performance.now();data=next;
      const d=data.device,p=data.profile;
      if(sim&&(!d||d.id!==sim.id||['disabled','suspended','revoked'].includes(d.state)))stop();
      const key=[p.revision,d?.id,d?.revision,sim?.id,data.phones.map(x=>x.key)].join('|');
      if(layoutKey!==key){
        clearView();layoutKey=key;
        const routes=p.alerts?'Main Feed'+(p.phone?(data.phones.some(t=>t.key===p.phone)?' and phone':' · review phone access'):''):'Alerts off';
        const heading=p.revision?p.name+' · '+data.serial+' · '+routes:'Register the capabilities of '+data.serial+'.';
        body.append(n('p',heading,'vp5-heading'));
        if(d){monitor();body.append(live,activity);}
        body.append(editor());
        if(p.revision){
          if(!d)body.append(activation());
          body.append(history);
        }
        message(d?.kind==='simulated'?'Simulation · Physical performance is unverified.':d?'Reported readings · Physical performance is unverified.':'Choose the components you want this device to report.');
      }else if(manual)message('Diagnostics refreshed.');
      if(d)paint(d,data.advice);
      showHistory();
    }
    const timer=setInterval(()=>{
      if(!current()||busy||!data)return;
      if(deviceView?.state==='connected'){
        const now=Date.parse(data.server_time)+performance.now()-updated;
        const stale=now-Date.parse(deviceView.last_contact)>90000;
        if(stale||(deviceView.report_source&&now-Date.parse(deviceView.last_report)>90000)){
          paint({...deviceView,state:stale?'offline':'connected',report_source:null,firmware_reported:null,
            components:deviceView.components.map(({id})=>({id,state:'unknown'}))},['Readings expired. Waiting for a current report.']);
        }
      }
      if(document.hidden)return;
      if(sim&&performance.now()>=due)void wrap(()=>report(sim));
      else if(data.device&&performance.now()-updated>10000)void wrap(()=>refresh());
    },1000);
    void wrap(()=>refresh());
    return {dispose(){
      disposed=true;clearInterval(timer);controller.abort();clearView();
      if(sim&&active())void end(sim.id,sim.revision).catch(()=>{});
      stop();
    }};
  }
  window.VP3ProductDevicesV5={mount};
})();
