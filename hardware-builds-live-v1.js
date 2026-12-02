(() => {
  'use strict';
  const n=(tag,text)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;return e;};
  window.VP3HardwareLiveV1={mount(root,cfg){
    const field=id=>root.querySelector('#vhs-live-'+id),unit=field('unit'),installation=field('installation'),status=field('status'),parts=field('parts');
    if(!unit||!cfg.deviceEndpoint)return {dispose(){},configurationChanged(){}};
    const endpoint=new URL(cfg.deviceEndpoint,location.href);
    if(endpoint.origin!==location.origin||endpoint.username||endpoint.password||endpoint.search||endpoint.hash||!endpoint.pathname.endsWith('/api/hardware-owned-devices-v1.php'))throw new Error('Invalid diagnostics endpoint');
    let disposed=false,pending=false,available=false,generation=0,units=[],devices=[],stamp=null,key='',selectedUnit='',selectedInstallation='';
    const controller=new AbortController();
    const active=()=>!disposed&&root.isConnected&&cfg.isActive();
    const configKey=()=>{const c=cfg.explorer.getDraft().configuration;return JSON.stringify([cfg.explorer.getId(),c.board,c.battery,c.speaker,c.lcd,c.camera]);};
    const profile=()=>({lyrat:'audio-starter-v1',s31:'screen-camera-starter-v1'})[cfg.explorer.getDraft().configuration.board]||null;
    function clear(text){cfg.explorer.setDiagnostics(null);parts.replaceChildren();if(text)status.textContent=text;}
    function choices(select,placeholder,items,value){select.replaceChildren(new Option(placeholder,''),...items.map(([id,label])=>new Option(label,id)));select.value=items.some(([id])=>id===value)?value:'';}
    function render(){
      if(!active()){clear('Diagnostics closed');return;}
      if(!available){unit.disabled=true;installation.disabled=true;clear('Current diagnostics unavailable. Refresh to verify this installation.');return;}
      unit.disabled=false;
      const matching=units.filter(row=>row.profile===profile());
      choices(unit,'Choose your kit…',matching.map(row=>[row.id,row.name+' · '+row.id.slice(-8)]),selectedUnit);selectedUnit=unit.value;
      const matches=devices.filter(row=>row.owned_unit_id===selectedUnit&&row.profile===profile());
      choices(installation,'Choose its installation…',matches.map(row=>[row.installation_id,row.name+' · '+(row.kind==='simulated'?'SIMULATION':'USB / device')+' · '+row.installation_id.slice(-8)]),selectedInstallation);
      selectedInstallation=installation.value;installation.disabled=!selectedUnit||!matches.length;
      if(!selectedUnit){selectedInstallation='';clear(matching.length?'No kit selected · planning view':'No purchased kit matches this board. Pair a purchased kit in My hardware.');return;}
      const row=matches.find(row=>row.installation_id===selectedInstallation);
      if(!row){clear(matches.length?'Choose this kit’s exact installation to see reports.':'This kit has no paired installation. Open My hardware to pair it.');return;}
      cfg.explorer.setDiagnostics(row,stamp);
      status.textContent=(row.kind==='simulated'?'SIMULATION · ':'')+row.name+' · '+row.state+' · '+
        ({usb_driver:'HomeServer USB driver report',simulation:'simulated serial / device report',device_report:'device-reported status'}[row.report_source]||'No fresh report')+
        ' · Board link: '+row.board_link+'. Physical function unverified.';
      parts.replaceChildren();
      for(const part of row.components||[]){
        const button=n('button',part.id.replaceAll('_',' '));button.type='button';button.className='hw-btn';button.dataset.liveComponent=part.id;
        button.addEventListener('click',()=>cfg.explorer.inspectComponent(part.id));parts.append(button);
      }
    }
    async function refresh(){
      if(!active()||pending)return;pending=true;const version=++generation;
      const aborter=new AbortController(),abort=()=>aborter.abort();controller.signal.addEventListener('abort',abort,{once:true});const timeout=setTimeout(abort,12000);
      try{
        const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',redirect:'error',signal:aborter.signal,
          headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.pageBinding},
          body:JSON.stringify({action:'list',owner_id:Number(cfg.ownerId),csrf_token:cfg.csrf})});
        const raw=await response.text();if(raw.length>1048576)throw new Error('Oversized diagnostics');
        const result=JSON.parse(raw);if(!response.ok||result.ok!==true||result.available!==true||!Array.isArray(result.units)||!Array.isArray(result.devices)||!Number.isFinite(Date.parse(result.server_time)))throw new Error('Diagnostics unavailable');
        if(!active()||version!==generation)return;
        units=result.units;devices=result.devices;stamp=result.server_time;available=true;render();
      }catch{
        if(active()&&version===generation){available=false;devices=[];render();}
      }finally{clearTimeout(timeout);controller.signal.removeEventListener('abort',abort);pending=false;}
    }
    function configurationChanged(){
      const next=configKey();if(next===key)return;key=next;selectedUnit=selectedInstallation='';clear('Build changed · select its purchased kit again');render();
    }
    unit.addEventListener('change',()=>{selectedUnit=unit.value;selectedInstallation='';clear();render();});
    installation.addEventListener('change',()=>{selectedInstallation=installation.value;clear();render();});
    field('refresh').addEventListener('click',()=>void refresh());
    key=configKey();unit.disabled=true;status.textContent='Loading kit diagnostics…';const timer=setInterval(()=>{if(!active()){clear('Diagnostics closed');return;}void refresh();},10000);
    void refresh();
    return {configurationChanged,refresh,dispose(){disposed=true;++generation;controller.abort();clearInterval(timer);clear();units=devices=[];selectedUnit=selectedInstallation='';}};
  }};
})();
