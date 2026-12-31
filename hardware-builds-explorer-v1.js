
(() => {
  'use strict';
  window.VP3HardwareExplorerV1={mount(root,options={}){
    if(!root)throw new Error('Hardware explorer root is required.');
    let disposed=false,diagnostics=null,diagnosticEpoch=0,diagnosticMono=0;
    const uid=()=>crypto.randomUUID();
    const el=id=>root.querySelector('#vhs-'+id);
    const esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const guides={lyrat:'https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/board-esp32-lyrat-mini-v1.2.html',s31:'https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html',lipo:'https://www.adafruit.com/product/2011',v25:'https://voltaicsystems.com/v25/',speaker:'https://www.adafruit.com/product/3351'};
    const catalog=options.catalog;
    let state={buildId:uid(),name:'VP3 audio test',board:'lyrat',battery:'lipo',speaker:true,lcd:false,camera:false,mode:'battery',unit:'in',yaw:-.36,elevation:.85,zoom:1,lift:50,selected:'part:board',records:{},customComponents:[],customName:'My board',customWidth:null,customDepth:null};
    let connections=[],partInfo={},faces=[],lines=[],objects=[],labels=[],project=null,frameRequest=0;
    const scene=options.product?root.querySelector('svg'):el('scene');
    const sourceLink=(url,label='Manufacturer guide')=>url?'<a href="'+esc(url)+'" target="_blank" rel="noopener noreferrer">'+label+'</a>':'';
    const dim=(a,footprint=false)=>a?(a.map(n=>state.unit==='in'?(n/25.4).toFixed(2):String(n)).join(' × ')+(state.unit==='in'?' in':' mm')+(footprint?' footprint':'')):'Dimensions not recorded';
    const boardDims=()=>state.board==='custom'&&state.customWidth&&state.customDepth?[state.customWidth,state.customDepth]:catalog.boards[state.board].dims;
    const recordKey=id=>{
      const boardIdentity=catalog.boards[state.board].id+(state.board==='custom'?'|'+state.customName+'|'+state.customWidth+'|'+state.customDepth:'');
      if(id.startsWith('part:')){const key=id.slice(5);const identity={board:boardIdentity,battery:catalog.batteries[state.battery].id,speaker:catalog.speaker.id,lcd:'espressif.lcd-sub3',camera:boardIdentity+'.camera',charger:state.board==='s31'?'usb-c-15w':'usb-a-5w',pc:'existing.computer',vp3:'vp3.system'};return id+'|'+identity[key];}
      return [boardIdentity,catalog.batteries[state.battery].id,state.speaker,state.lcd,state.camera,state.mode,id].join('|');
    };
    const manual=id=>state.records[recordKey(id)]||'unverified';
    const componentPart={controller:'board',microphone:'board',speaker:'speaker',power:'battery',display:'lcd',touch:'lcd',camera:'camera'};
    const liveNames={controller:'Controller',microphone:'Microphone',speaker:'Speaker',power:'Power',display:'Display',touch:'Touch',camera:'Camera'};
    function liveParts(id){
      if(options.product)return (diagnostics?.components||[]).filter(c=>c.id===id);
      if(!diagnostics||diagnostics.profile!==({lyrat:'audio-starter-v1',s31:'screen-camera-starter-v1'})[state.board])return [];
      const now=diagnosticEpoch+performance.now()-diagnosticMono,at=Date.parse(diagnostics.last_report||''),contact=Date.parse(diagnostics.last_contact||'');
      const current=diagnostics.state==='connected'&&Number.isFinite(at)&&Number.isFinite(contact)&&at<=now&&contact<=now&&now-at<=90000&&now-contact<=90000;
      return (diagnostics.components||[]).filter(part=>componentPart[part.id]===id).map(part=>({...part,
        state:current&&part.fresh&&['ready','error','unavailable'].includes(part.state)?part.state:'unknown',
        fresh:current&&part.fresh===true,age:Number.isFinite(at)?Math.max(0,Math.floor((now-at)/1000)):null}));
    }
    function liveState(id){const parts=liveParts(id);return !parts.length?null:['error','unavailable','unknown','ready'].find(value=>parts.some(p=>p.state===value));}
    const liveLabel=part=>part.state==='ready'?(diagnostics.kind==='simulated'?'Simulated ready':'Driver reported ready'):part.state==='unknown'?'Unknown / stale':part.state[0].toUpperCase()+part.state.slice(1);
    function liveInspector(id){
      const parts=liveParts(id);if(!parts.length)return '';
      const metric=(key,value)=>({uptime_seconds:value+' s uptime',free_heap_bytes:value+' B free heap',supply_mv:value+' mV supply',battery_percent:value+'% battery'})[key]||'';
      return '<section class="hw-live-inspector"><strong>'+(diagnostics.kind==='simulated'?'SIMULATION':'Reported diagnostics')+'</strong><p class="hw-small">'+esc(diagnostics.name)+' · '+esc(diagnostics.installation_id.slice(-8))+'</p><dl class="hw-small">'+parts.map(part=>'<dt>'+liveNames[part.id]+'</dt><dd data-diagnostic-component="'+part.id+'" data-live-state="'+part.state+'">'+esc(liveLabel(part))+(part.fresh&&part.error_code?' · '+esc(part.error_code):'')+(part.fresh?Object.entries(part.measurements||{}).map(([key,value])=>' · '+esc(metric(key,value))).join(''):'')+'</dd>').join('')+'</dl><p class="hw-small hw-muted">Report age: '+(parts[0].age===null?'not received':parts[0].age+' s')+'. Driver initialization is not physical acceptance. Capture permission remains separate.</p></section>';
    }
    function makeConnections(){
      const b=catalog.boards[state.board],usb=b.usb||'unknown USB';
      const items=[];
      const add=(id,title,from,to,kind,status,fields,active=true,blocked=false)=>items.push({id,title,from,to,kind,status,fields,active,blocked});
      if(state.board==='custom'){
        add('battery','Battery → board','battery','board','power','Specs needed',{'Need':'Board input voltage, current limit, connector and charger specifications.','Tools':'Unknown until the exact board is documented.','Result':'No direct power compatibility established.'},state.mode==='battery',true);
      } else if(state.battery==='lipo'&&b.rawBattery){
        add('battery','LiPo → battery socket','battery','board','power','Check polarity',{'Plug':'2-pin, 2.0 mm battery socket; attached JST-PH lead.','Need':'Confirm + / − against the board markings before plugging in.','Tools':'None if polarity matches; matching adapter or repinning if it does not.','Power':'3.7 V single cell; onboard charger via the Power USB port.'},true);
      } else if(state.battery==='lipo'){
        add('battery','LiPo → 5 V module → board','battery','board','power','Extra hardware needed',{'Gap':'Raw 3.7 V LiPo cannot power a USB input directly.','Need':'A suitable protected charger / regulated 5 V power module, matching leads and current capacity. Not in this kit.','Tools':'Depends on the chosen module; wiring or soldering may be required.','Result':'Blocked until an actual power module is selected and validated.'},state.mode==='battery',true);
      } else {
        add('battery','V25 USB-A → Power USB','battery','board','power','Plug in',{'Cable':'USB-A → '+usb+'; one of the two kit leads.','Power':'5 V from a V25 USB-A Always On output.','Limit':'Each USB-A: 2 A; both outputs: 3 A combined. Validate peak board load.','Tools':'None for the USB connection.'},state.mode==='battery');
      }
      if(state.speaker){
        add('speaker','Board → speaker','board','speaker','audio',state.board==='s31'?'Check housing fit':state.board==='custom'?'Specs needed':'Plug in',state.board==='custom'?{'Need':'Amplifier output rating, speaker impedance and connector pinout.','Result':'No compatibility established.'}:{'Plug':state.board==='lyrat'?'2-pin JST-PH, 2.0 mm.':'Board: 2-pin, 2.0 mm; speaker: JST-PH. Confirm housing / latch fit.','Load':'4 Ω, rated 3 W. One mono speaker; '+(state.board==='s31'?'use one output channel.':'use the speaker output.'),'Tools':state.board==='lyrat'?'None with the attached matching lead.':'None if the housing mates; matching pigtail needed otherwise.','Firmware':'Enable the codec and amplifier; route audio to the chosen output.'},state.mode!=='charge',state.board==='custom');
      }
      if(state.mode==='program'||(state.mode==='charge'&&state.battery==='lipo'&&state.board==='lyrat')){
        add('power','Wall adapter → Power USB','charger','board','power',state.board==='custom'?'Specs needed':'Plug in',{'Cable':state.board==='s31'?'Fixed USB-C lead on the 5.1 V / 3 A supply.':'5 V USB-A adapter + USB-A → Micro-B lead.','Port':'Use the board port labeled Power.','Use':state.mode==='charge'?'Initial charging with board switched OFF.':'Dedicated supply during flashing and bench tests.','Tools':'None for a matching USB plug.'},true,state.board==='custom');
      }
      if(state.mode==='program'){
        add('data','Computer → UART USB','pc','board','data',state.board==='custom'?'Specs needed':'Software setup',{'Cable':'USB-A → '+usb+' with data wires.','Port':'UART / USB-to-serial, separate from Power.','Need':'Computer + ESP-IDF / board support + the VP3 board adapter.','Driver':'Install the USB-UART driver if the serial port is not detected.','Result':'USB connection alone does not install VP3 firmware.'},true,state.board==='custom');
      }
      if(state.mode==='charge'&&state.battery==='v25'){
        add('charge','Wall adapter → V25 side USB-C','charger','battery','power','Plug in',{'Plug':'USB-C into the V25 side charging input.','Avoid':'Do not use the top USB-C PD port while using Always On.','Need':state.board==='s31'?'Kit USB-C wall supply.':'A USB-A → USB-C charge lead; supplied with the V25.','Use':'Board disconnected in this charging view.'});
      }
      if(state.mode==='charge'&&state.battery==='lipo'&&state.board!=='lyrat'){
        add('charge','LiPo charging module required','charger','battery','power','Extra hardware needed',{'Gap':'This board has no verified raw-LiPo charging path.','Need':'Select a suitable single-cell charger / power module.','Result':'No charger-to-battery connection is shown as ready.'},true,true);
      }
      if(state.board==='s31'&&state.lcd){add('lcd','Main board → LCD subboard','board','lcd','internal','Seat connector',{'Plug':'Supplied LCD subboard into the board LCD connector.','Tools':'No soldering for the supplied board connection; mounting still needed.','Firmware':'LCD / touch driver and VP3 screen UI required.'},state.mode!=='charge');}
      if(state.board==='s31'&&state.camera){add('camera','Main board → fitted camera','board','camera','internal','Already fitted',{'Plug':'Camera arrives installed on this board variant.','Tools':'No additional camera module needed for this starter.','Firmware':'Camera driver and VP3 capture / streaming integration.','Consent':'Camera permission OFF; installation is not capture consent.'},state.mode!=='charge');}
      if(state.mode!=='charge'){add('wireless','Wi-Fi → VP3','board','vp3','wireless','Firmware + pairing',{'Need':'Configured network, authenticated pairing and device credentials.','SDK':'Proposed protocol: vp3.device.v1. The build record tracks planned hardware separately from a paired device.','Features':'Calls, chat, announcements and media need implemented firmware / backend paths.','Status':'Unpaired; physical device transport has not been established.'});}
      connections=items;
    }
    function buildPartInfo(){
      const b=catalog.boards[state.board],bat=catalog.batteries[state.battery];
      partInfo={
        board:{title:state.board==='custom'?state.customName:b.name,short:b.short,dims:boardDims(),footprint:state.board!=='s31',fields:{'Hardware':b.note,'Firmware':'Installation unverified for this build.','Identity':'No device or installation has been paired.'},url:guides[state.board]},
        battery:{title:bat.name,short:bat.short,dims:bat.dims,fields:{'Output':bat.kind==='raw-lipo'?'3.7 V nominal single cell':'5 V USB-A Always On','Connection':bat.note,'Fit':state.battery==='lipo'&&state.board==='s31'?'Regulated 5 V module required.':'See the Battery connection requirements.'},url:guides[state.battery]},
        charger:{title:state.board==='s31'?'15 W USB-C wall supply':'5 V / 1 A USB-A adapter',short:'Wall supply',dims:null,fields:{'Role':state.mode==='charge'?'Battery charging source':'Bench power source','Cable':state.board==='s31'?'Fixed USB-C lead':'Removable USB-A lead','Geometry':'Illustrative body; dimensions not verified.'}},
        pc:{title:'Your computer',short:'Computer',dims:null,fields:{'Included':'Existing computer; not a kit purchase.','Role':'Flash firmware and inspect serial diagnostics.','Cable':state.board==='s31'?'USB-A → USB-C data lead':'USB-A → Micro-B data lead'}},
        vp3:{title:'VP3 system',short:'VP3 · Wi-Fi',dims:null,fields:{'Role':'Account, pairing, policy, Agent and device services.','Connection':'Device transport requires authenticated pairing.','Authority':'Hardware capabilities do not grant permissions.'}}
      };
      if(state.speaker) partInfo.speaker={title:catalog.speaker.name,short:'Speaker',dims:catalog.speaker.dims,fields:{'Load':'4 Ω · 3 W · mono','Lead':catalog.speaker.connector,'Length':'Attached speaker cable: 22.5 in / 57.15 cm.'},url:guides.speaker};
      if(state.board==='s31'&&state.lcd) partInfo.lcd={title:'4.3-inch LCD subboard',short:'LCD subboard',dims:[106.5,83.2],footprint:true,fields:{'Part':'ESP32-S3-LCD-EV-Board-SUB3','Assembly':'Supplied with the selected Korvo kit.','Readiness':'Screen driver and VP3 UI still required.'},url:guides.s31};
      if(state.board==='s31'&&state.camera) partInfo.camera={title:'Fitted camera module',short:'Camera',dims:null,fields:{'Hardware':'Camera type depends on the shipped variant.','Assembly':'Already fitted; shown separately for inspection.','Consent':'OFF · device pairing and camera permission required.'},url:guides.s31};
      for(const part of state.customComponents||[]){
        partInfo['custom-'+part.id]={title:part.name,short:part.name,dims:part.width_mm&&part.depth_mm?[part.width_mm,part.depth_mm,...(part.height_mm?[part.height_mm]:[])]:null,
          fields:{'Status':'Unverified additional component','Connector':part.connector||'Not recorded','SDK':part.sdk_change_required?'Custom SDK review requested':'Driver compatibility unverified','Notes':part.notes||'Connection requirements need review.'}};
      }
    }
    function setCatalogUI(){
      el('board').value=state.board;el('battery').value=state.battery;el('mode').value=state.mode;
      el('speaker').checked=state.speaker;el('lcd').checked=state.lcd;el('camera').checked=state.camera;
      el('lcd').disabled=state.board!=='s31';el('camera').disabled=state.board!=='s31';
      el('custom-fields').hidden=state.board!=='custom';el('lift-field').hidden=!(state.board==='s31'&&state.lcd);
      el('custom-name').value=state.customName;el('custom-width').value=state.customWidth||'';el('custom-depth').value=state.customDepth||'';
      el('build-name').value=state.name;el('zoom').value=Math.round(state.zoom*100);el('zoom-value').textContent=Math.round(state.zoom*100)+'%';
      el('lift').value=state.lift;el('lift-value').textContent=state.lift+'%';el('units').textContent=state.unit==='in'?'Inches':'Millimeters';
      root.querySelectorAll('[data-preset]').forEach(btn=>btn.setAttribute('aria-pressed',String((btn.dataset.preset==='audio'&&state.board==='lyrat'&&state.battery==='lipo')||(btn.dataset.preset==='screen'&&state.board==='s31'&&state.battery==='v25'))));
      el('fit').textContent=state.board==='custom'?'Board specifications needed':state.board==='s31'&&state.battery==='lipo'?'Power module missing':state.battery==='lipo'?'Battery polarity check required':state.board==='s31'&&state.speaker?'Speaker housing check required':'USB power connection matches';
      el('fit-detail').textContent='Firmware support and physical testing remain separate.';
      const playback=el('player-board'), checks=el('player-check');
      if(playback&&checks){
        playback.textContent=state.board==='lyrat'?'Audio Starter can record a short mono clip in RAM. USB audio transport and full album playback are unverified.':
          state.board==='s31'?'Screen + camera remains a bench kit. Check its output route and the full album before considering a player build.':
          'A custom board needs an identified revision, supported decoder and independent output measurements.';
        checks.hash=state.board==='lyrat'?'starter':state.board==='s31'?'s31':'custom';
      }
      el('camera-ready').textContent=state.camera?'Camera installed ≠ camera enabled':'No camera in this build';
      el('camera-readiness').textContent=state.camera?'Capture integration required; camera and mic permissions remain OFF.':'Mic access remains off until the user grants permission.';
      el('cable-note').textContent=state.board==='s31'?'Kit leads: 2 × USB-A → USB-C, 3 ft each. Only the connection view changes; unused leads remain in the kit.':'Kit leads: 2 × USB-A → Micro-B, 3 ft each. A V25 also includes its USB-C charging lead.';
    }
    function renderInspector(){
      const [type,id]=state.selected.split(':');
      const detail=type==='part'?partInfo[id]:connections.find(x=>x.id===id);
      if(!detail){state.selected='part:board';return renderInspector();}
      const fields=detail.fields;
      let content='<span class="status-word">'+esc(type==='part'?detail.title:detail.title)+'</span>';
      if(type==='part') content+='<span class="hw-tabular">'+esc(dim(detail.dims,detail.footprint))+'</span>';
      else content+='<span>'+esc(detail.status)+(detail.active?'':' · inactive in this view')+'</span>';
      content+='<dl class="hw-small">'+Object.entries(fields).map(([k,v])=>'<dt>'+esc(k)+'</dt><dd>'+esc(v)+'</dd>').join('')+'</dl>';
      content+=sourceLink(detail.url||(type==='connection'?(id==='charge'&&state.battery==='v25'?guides.v25:guides[state.board]):null));
      if(type==='part')content+=liveInspector(id);
      el('detail').innerHTML=content;
      el('inspect').value=state.selected;
      const choices=type==='part'?[['unverified','Planned'],['received','On hand · my report'],['installed','Installed · my report']]:[['unverified','Not checked'],['connected','Connected · my report'],['tested','Tested · my report'],['adapter','Needs adapter']];
      el('record-label').textContent=type==='part'?'My component status':'My connection status';
      el('record-status').innerHTML=choices.map(([v,t])=>'<option value="'+v+'">'+t+'</option>').join('');
      el('record-status').value=manual(state.selected);
      root.querySelectorAll('[data-connection]').forEach(btn=>btn.setAttribute('aria-pressed',String(state.selected==='connection:'+btn.dataset.connection)));
    }
    function renderOptions(){
      el('inspect').innerHTML='<optgroup label="Components">'+Object.entries(partInfo).map(([id,p])=>'<option value="part:'+id+'">'+esc(p.title)+'</option>').join('')+'</optgroup><optgroup label="Connections">'+connections.map(c=>'<option value="connection:'+c.id+'">'+esc(c.title)+'</option>').join('')+'</optgroup>';
      el('connections').innerHTML=connections.map(c=>'<button type="button" class="hw-btn" data-connection="'+c.id+'" aria-pressed="false">'+esc(c.title)+(c.active?'':' · unused')+'</button>').join('');
    }
    function select(value){
      state.selected=value;
      if(options.product)options.onInspect(value.slice(5));
      else renderInspector();
      scheduleDraw();
    }
    function refresh(){makeConnections();buildPartInfo();setCatalogUI();renderOptions();renderInspector();scheduleDraw();options.onChange?.();}

    // Object geometry is in millimeters; port positions and populated part heights are schematic.
    const V=(x,y,z)=>[x,y,z];
    const add=(a,b)=>a.map((v,i)=>v+b[i]);
    function polygon(points,fill,id,stroke=true){faces.push({points,fill,id,stroke});}
    const material={pcb:'color-mix(in srgb,var(--hw-text) 18%,var(--hw-bg))',metal:'var(--hw-metal)',plastic:'var(--hw-plastic)',screen:'color-mix(in srgb,var(--hw-text) 88%,var(--hw-bg))',label:'var(--hw-bg)',chip:'color-mix(in srgb,var(--hw-text) 64%,var(--hw-bg))',module:'color-mix(in srgb,var(--hw-text) 8%,var(--hw-bg))',gap:'color-mix(in srgb,var(--hw-text) 6%,var(--hw-bg))'};
    function box(id,x,y,z,w,d,h,mat='metal',remember=false){
      const p=[V(x-w/2,y-d/2,z),V(x+w/2,y-d/2,z),V(x+w/2,y+d/2,z),V(x-w/2,y+d/2,z),V(x-w/2,y-d/2,z+h),V(x+w/2,y-d/2,z+h),V(x+w/2,y+d/2,z+h),V(x-w/2,y+d/2,z+h)];
      const f=material[mat]||mat;
      [[0,3,2,1],[0,1,5,4],[1,2,6,5],[2,3,7,6],[3,0,4,7],[4,5,6,7]].forEach((v,i)=>polygon(v.map(j=>p[j]),i===5?f:'color-mix(in srgb,'+f+' '+(i%2?82:92)+'%,var(--hw-text))',id));
      if(remember)objects.push({id,points:p,center:V(x,y,z+h/2)});
      return p;
    }
    function plate(id,x,y,z,w,d,fill){polygon([V(x-w/2,y-d/2,z),V(x+w/2,y-d/2,z),V(x+w/2,y+d/2,z),V(x-w/2,y+d/2,z)],material[fill]||fill,id);}
    function ellipse(id,x,y,z,rx,ry,fill){const p=[];for(let a=0;a<40;a++){const t=a*Math.PI/20;p.push(V(x+Math.cos(t)*rx,y+Math.sin(t)*ry,z));}polygon(p,material[fill]||fill,id);}
    function wire(id,a,b,kind,blocked=false){
      const mid=V((a[0]+b[0])/2,(a[1]+b[1])/2,Math.max(a[2],b[2])+14);
      const p=[];for(let i=0;i<=24;i++){const t=i/24,u=1-t;p.push(a.map((v,j)=>u*u*v+2*u*t*mid[j]+t*t*b[j]));}
      lines.push({id,points:p,kind,blocked});
    }
    // Exploded schematic. Only configured modules get geometry or a live label.
    function productGeometry(){
      partInfo={};
      const parts=new Map((diagnostics?.components||[]).map(p=>[p.id,p]));
      const title={controller:'Controller',power:'Power',contact:'Contact',pressure:'Pressure'};
      const module=(id,x,y,z,w,d,h)=>{
        const part=parts.get(id);
        if(!part)return;
        const m=part.measurements||{};
        const active=m.pressed===1||m.open===1;
        const fill=part.state==='error'?'#f25e52':part.state==='unavailable'?'#f7ad4c':part.state!=='ready'?'#acbcc4':
          m.battery_percent<=20?'#f7ad4c':active?'#f0bd46':id==='controller'?'#187f76':'#51b6a8';
        partInfo[id]={title:active?(id==='pressure'?'Pressed':'Open'):title[id]};
        box(id,x,y,z,w,d,h,fill,true);
      };
      box(null,0,0,0,210,128,6,'#415566',true);
      for(let i=-9;i<=9;i++)plate(null,i*10,0,6.1,5,118,'#58707e');
      module('controller',-54,33,19,61,32,3);
      if(parts.has('controller')){
        box('controller',-62,33,22,22,19,4,'#263b48');
        for(let i=-5;i<=5;i++)plate('controller',-54+i*5,46,22.2,2,3,'#edce81');
        box('controller',-27,33,22,9,14,5,'#e3e9eb');
      }
      module('power',24,33,19,60,28,9);
      if(parts.has('power'))box('power',54,33,23,4,10,3,'#263b48');
      module('contact',79,33,19,19,30,8);
      module('pressure',0,-22,31,182,58,5);
      if(parts.has('pressure')){
        for(let i=-5;i<=5;i++)plate('pressure',i*15,-22,36.2,10,42,'#ffffff49');
      }
    }
    function geometry(){
      faces=[];lines=[];objects=[];labels=[];
      if(options.product)return productGeometry();
      const b=catalog.boards[state.board],dims=boardDims()||[77,72],w=dims[0],d=dims[1],s31=state.board==='s31';
      const bx=-w/2-75,sx=w/2+69;
      const bat=catalog.batteries[state.battery],bw=bat.dims[0],bd=bat.dims[1],bh=bat.dims[2];
      const positions={board:V(0,0,0),battery:V(bx,18,0),speaker:V(sx,14,0),charger:V(bx,-91,0),pc:V(sx,-91,0),vp3:V(0,92,24)};
      box('board',0,0,0,w,d,1.6,'pcb',true);
      if(state.board==='custom'){
        plate('board',0,0,1.8,w*.65,d*.55,'module');
      }else{
        box('board',-w*.18,d*.16,1.6,w*.32,d*.36,3,'module');
        for(let i=0;i<5;i++)plate('board',-w*.18,d*.29-i*2,4.7,w*.21,.6,'metal');
        box('board',w*.12,-d*.04,1.6,12,12,2.3,'chip');
        box('board',w*.30,-d*.18,1.6,9,9,2,'chip');
        for(let i=0;i<6;i++)box('board',-w*.30+i*w*.12,-d*.32,1.6,5.5,4.5,2.6,'metal');
        const usbW=s31?9:8;
        box('board',-w/2+14,-d/2,1.7,usbW,7,3.6,'metal');box('board',-w/2+31,-d/2,1.7,usbW,7,3.6,'metal');
        plate('board',-w/2+14,-d/2-1,5.4,usbW-2,3,'chip');plate('board',-w/2+31,-d/2-1,5.4,usbW-2,3,'chip');
        box('board',w/2-4,d*.25,1.6,7,8,5,'module');
        if(!s31)box('board',-w/2+4,d*.27,1.6,7,8,5,'module');
        for(const [x,y]of[[-w/2+4,-d/2+4],[w/2-4,-d/2+4],[w/2-4,d/2-4],[-w/2+4,d/2-4]])ellipse('board',x,y,1.8,1.6,1.6,'label');
        ellipse('board',w*.3,d*.34,2.4,3,3,'metal');ellipse('board',w*.3,d*.34,2.5,1.2,1.2,'chip');
      }
      box('battery',bx,18,0,bw,bd,bh,state.battery==='lipo'?'metal':'plastic',true);
      if(state.battery==='lipo'){
        plate('battery',bx,18,bh+.2,bw*.66,bd*.64,'label');
        for(let i=0;i<3;i++)plate('battery',bx-2,12+i*4,bh+.3,bw*.43,.6,'metal');
      }else{
        plate('battery',bx,18,bh+.2,bw-9,bd-9,'metal');
        for(let i=0;i<4;i++)ellipse('battery',bx-12+i*8,39,bh+.4,.9,.9,'label');
        box('battery',bx-bw/2,4,bh*.55,4,9,3,'metal');
        for(const py of[8,30]){box('battery',bx+bw/2,py,bh*.44,5,14,5,'metal');plate('battery',bx+bw/2+.2,py,bh*.44+5.2,3,10,'chip');}
      }
      if(state.speaker){
        box('speaker',sx,14,0,70,30,17,'plastic',true);
        ellipse('speaker',sx,14,17.3,29,12,'metal');ellipse('speaker',sx,14,17.5,23,9,'chip');ellipse('speaker',sx,14,17.7,17,7,'metal');ellipse('speaker',sx,14,18,7,5,'plastic');
        for(const x of[-31,31])for(const y of[-11,11])ellipse('speaker',sx+x,14+y,17.4,1.2,1.2,'label');
      }
      box('charger',bx,-91,0,31,23,36,state.board==='s31'?'module':'metal',true);
      box('charger',bx-6,-91,36,2,6,12,'metal');box('charger',bx+6,-91,36,2,6,12,'metal');
      box('charger',bx,-104,9,14,4,7,'chip');
      box('pc',sx,-91,0,64,43,2.5,'metal',true);
      plate('pc',sx,-88,2.8,51,23,'chip');plate('pc',sx,-102,3,20,5,'module');
      box('pc',sx,-70,2.5,64,2,37,'plastic');
      polygon([V(sx-28,-71.2,7),V(sx+28,-71.2,7),V(sx+28,-71.2,35),V(sx-28,-71.2,35)],'var(--hw-metal)','pc');
      box('vp3',0,92,24,42,17,23,'module',true);
      for(let i=0;i<3;i++){box('vp3',-13+i*13,92,47.1,6,10,.6,'metal');}
      (state.customComponents||[]).forEach((part,index)=>{box('custom-'+part.id,(index%3-1)*110,-170-Math.floor(index/3)*85,0,part.width_mm||25,part.depth_mm||25,part.height_mm||6,'module',true);});
      const lcdZ=16+state.lift*.45;
      if(s31&&state.lcd){
        box('lcd',0,-3,lcdZ,w,83.2,5,'module',true);
        plate('lcd',0,-3,lcdZ+5.1,w-7,67,'screen');
        ellipse('lcd',0,-3,lcdZ+5.3,10,10,'module');ellipse('lcd',0,-3,lcdZ+5.5,6.5,6.5,'metal');
        for(let i=0;i<2;i++)plate('lcd',0,-24-i*4,lcdZ+5.5,35-i*10,1,'metal');
        for(const x of[-w/2+6,w/2-6]){box('lcd',x,28,8,2,2,lcdZ-8,'metal');}
      }
      const cameraY=d/2-7+(state.lcd?state.lift*.7:0),cameraZ=11+(state.lcd?state.lift*.2:0);
      if(s31&&state.camera){
        box('camera',w*.32,cameraY,cameraZ,13,13,3,'pcb',true);box('camera',w*.32,cameraY,cameraZ+3,9,9,5,'chip');ellipse('camera',w*.32,cameraY,cameraZ+8.2,4.2,4.2,'metal');ellipse('camera',w*.32,cameraY,cameraZ+8.4,2.7,2.7,'screen');
      }
      const p={board:{battery:V(-w/2,d*.27,5),speaker:V(w/2,d*.25,5),power:V(-w/2+14,-d/2-4,3),data:V(-w/2+31,-d/2-4,3),lcd:V(0,12,6),camera:V(w*.32,d/2-7,9),wireless:V(0,d/2,7)},battery:{output:V(bx+bw/2,18,state.battery==='lipo'?4:12),charge:V(bx-bw/2,4,state.battery==='lipo'?4:12)},speaker:V(sx-35,14,7),charger:V(bx,-105,12),pc:V(sx-32,-91,2),lcd:V(0,12,lcdZ),camera:V(w*.32,cameraY,cameraZ),vp3:V(0,83,35)};
      for(const c of connections){
        if(!c.active)continue;
        let a,bp;
        if(c.id==='battery'){a=p.battery.output;bp=state.battery==='lipo'?p.board.battery:p.board.power;}
        if(c.id==='speaker'){a=p.board.speaker;bp=p.speaker;}
        if(c.id==='power'){a=p.charger;bp=p.board.power;}
        if(c.id==='data'){a=p.pc;bp=p.board.data;}
        if(c.id==='charge'){a=p.charger;bp=p.battery.charge;}
        if(c.id==='lcd'){a=p.board.lcd;bp=p.lcd;}
        if(c.id==='camera'){a=p.board.camera;bp=p.camera;}
        if(c.id==='wireless'){a=p.board.wireless;bp=p.vp3;}
        if(a&&bp)wire(c.id,a,bp,c.kind,c.blocked);
        if(c.blocked&&c.id==='battery'&&state.board==='s31'){
          const mid=V((a[0]+bp[0])/2,(a[1]+bp[1])/2,12);box('gap',mid[0],mid[1],12,24,18,8,'gap',true);partInfo.gap={title:'Unselected power module',short:'5 V module needed',dims:null,fields:{'Status':'Missing from this build.','Need':'Choose and verify a charger / regulated 5 V power module.','Result':'The dashed route is a requirement, not a working cable.'}};
        }
      }
      return {positions,ports:p};
    }
    function cameraTransform(v){
      const c=Math.cos(state.yaw),s=Math.sin(state.yaw),ce=Math.cos(state.elevation),se=Math.sin(state.elevation);
      const x=c*v[0]-s*v[1],y=s*v[0]+c*v[1],depth=y*ce-v[2]*se;
      const factor=900/(900+depth);
      return{x:x*factor,y:-(y*se+v[2]*ce)*factor,depth};
    }
    // BSP ordering preserves occlusion for components on a large board face.
    function depthOrder(polygons,segments){
      const dot=(a,b)=>a.reduce((s,n,i)=>s+n*b[i],0),cross=(a,b)=>[a[1]*b[2]-a[2]*b[1],a[2]*b[0]-a[0]*b[2],a[0]*b[1]-a[1]*b[0]],sub=(a,b)=>a.map((v,i)=>v-b[i]);
      function makePlane(p){const n=cross(sub(p[1],p[0]),sub(p[2],p[0])),len=Math.hypot(...n);if(len<1e-8)return null;const normal=n.map(x=>x/len);return{normal,d:dot(normal,p[0])};}
      function split(item,plane){
        const distances=item.points.map(p=>dot(plane.normal,p)-plane.d),front=distances.some(d=>d>1e-5),back=distances.some(d=>d< -1e-5);
        if(!front&&!back)return{same:item};if(!back)return{front:item};if(!front)return{back:item};
        const fp=[],bp=[],count=item.points.length;
        for(let i=0;i<count;i++){
          const a=item.points[i],da=distances[i];if(da>=-1e-5)fp.push(a);if(da<=1e-5)bp.push(a);
          if(item.kind==='segment'&&i===count-1)break;
          const j=(i+1)%count,b=item.points[j],db=distances[j];
          if((da>1e-5&&db< -1e-5)||(da< -1e-5&&db>1e-5)){const t=da/(da-db),p=a.map((v,k)=>v+(b[k]-v)*t);fp.push(p);bp.push(p);}
        }
        return{front:{...item,points:fp},back:{...item,points:bp}};
      }
      function build(items,level=0){
        if(!items.length)return null;
        const first=items.find(x=>makePlane(x.points));if(!first)return null;
        const plane=makePlane(first.points),same=[],front=[],back=[];
        for(const item of items){const parts=split(item,plane);if(parts.same)same.push(parts.same);if(parts.front)front.push(parts.front);if(parts.back)back.push(parts.back);}
        if(level>90)return{leaf:items};
        return{plane,same,front:build(front,level+1),back:build(back,level+1)};
      }
      const tree=build(polygons.map(x=>({...x,kind:'face'})));
      function insert(node,item){
        if(!node)return{leaf:[item]};if(node.leaf){node.leaf.push(item);return node;}
        const parts=split(item,node.plane);if(parts.same)node.same.push(item);if(parts.front)node.front=insert(node.front,parts.front);if(parts.back)node.back=insert(node.back,parts.back);return node;
      }
      for(const item of segments)insert(tree,{...item,kind:'segment'});
      const camera=[-Math.sin(state.yaw)*Math.cos(state.elevation)*900,-Math.cos(state.yaw)*Math.cos(state.elevation)*900,Math.sin(state.elevation)*900],ordered=[];
      function walk(node){if(!node)return;if(node.leaf){node.leaf.sort((a,b)=>b.points.map(cameraTransform).reduce((n,p)=>n+p.depth,0)/b.points.length-a.points.map(cameraTransform).reduce((n,p)=>n+p.depth,0)/a.points.length);ordered.push(...node.leaf);return;}const side=dot(node.plane.normal,camera)-node.plane.d>=0;walk(side?node.back:node.front);ordered.push(...node.same);walk(side?node.front:node.back);}
      walk(tree);return ordered;
    }
    function draw(){
      frameRequest=0;if(disposed)return;
      const width=Math.max(280,scene.getBoundingClientRect().width||600),height=width<350?330:width<520?370:402;
      scene.setAttribute('viewBox','0 0 '+width+' '+height);
      geometry();
      const all=objects.flatMap(o=>o.points).concat(lines.flatMap(l=>l.points)).map(cameraTransform);
      const minX=Math.min(...all.map(p=>p.x)),maxX=Math.max(...all.map(p=>p.x)),minY=Math.min(...all.map(p=>p.y)),maxY=Math.max(...all.map(p=>p.y));
      const scale=Math.min((width-50)/(maxX-minX),(height-74)/(maxY-minY))*state.zoom;
      const cx=(minX+maxX)/2,cy=(minY+maxY)/2;
      project=v=>{const p=cameraTransform(v);return{x:(p.x-cx)*scale+width/2,y:(p.y-cy)*scale+height/2-5,depth:p.depth};};
      const pt=p=>p.x.toFixed(2)+','+p.y.toFixed(2);
      let grid='';
      for(let i=-250;i<=250;i+=25){for(const [a,b]of[[V(i,-145,-2),V(i,125,-2)],[V(-250,i,-2),V(250,i,-2)]]){const x=project(a),y=project(b);grid+='<line x1="'+x.x.toFixed(2)+'" y1="'+x.y.toFixed(2)+'" x2="'+y.x.toFixed(2)+'" y2="'+y.y.toFixed(2)+'" stroke="var(--hw-rule)" stroke-width=".55"/>';}}
      const segments=[],edgeKeys=new Set();
      for(const face of faces){
        for(let i=0;i<face.points.length;i++){
          const a=face.points[i],b=face.points[(i+1)%face.points.length],key=[a.join(','),b.join(',')].sort().join('|')+'|'+face.id;
          if(edgeKeys.has(key))continue;edgeKeys.add(key);
          const selected=state.selected==='part:'+face.id;
          segments.push({id:face.id,points:[a,b],color:selected?'var(--hw-accent)':'var(--hw-edge)',width:selected?1.25:.7,isWire:false});
        }
      }
      const hit=[];
      lines.forEach(l=>{
        const selected=state.selected==='connection:'+l.id,related=state.selected==='part:'+connections.find(c=>c.id===l.id)?.from||state.selected==='part:'+connections.find(c=>c.id===l.id)?.to;
        const color=selected?'var(--hw-accent)':l.blocked?'var(--hw-warning)':related?'var(--hw-edge)':'var(--hw-edge)';
        for(let i=0;i<l.points.length-1;i++){
          const a=project(l.points[i]),b=project(l.points[i+1]);
          const dashed=l.kind==='wireless'||l.blocked;
          if(dashed&&Math.floor(i/2)%2)continue;
          segments.push({id:l.id,points:[l.points[i],l.points[i+1]],color,width:selected?3.5:l.kind==='internal'?2:2.4,isWire:true});
        }
        hit.push('<polyline points="'+l.points.map(project).map(pt).join(' ')+'" fill="none" stroke="transparent" stroke-width="18" data-wire="'+l.id+'"/>');
      });
      const paint=depthOrder(faces,segments).map(f=>{
        if(f.kind==='segment'){const a=project(f.points[0]),b=project(f.points[1]);return'<line x1="'+a.x.toFixed(2)+'" y1="'+a.y.toFixed(2)+'" x2="'+b.x.toFixed(2)+'" y2="'+b.y.toFixed(2)+'" stroke="'+f.color+'" stroke-width="'+f.width+'" stroke-linecap="round" '+(f.isWire?'data-wire':'data-part')+'="'+f.id+'"/>';}
        return'<polygon points="'+f.points.map(project).map(pt).join(' ')+'" fill="'+f.fill+'" stroke="'+f.fill+'" stroke-width="1" '+(f.id?'data-part="'+f.id+'"':'')+'/>';
      });
      const taken=[];let labelMarkup='';
      const priority=objects.slice().sort((a,b)=>(a.id==='board'?-1:0)-(b.id==='board'?-1:0));
      for(const obj of priority){
        const info=partInfo[obj.id];if(!info)continue;
        const pp=obj.points.map(project),anchor=project(obj.center);
        const bb={left:Math.min(...pp.map(p=>p.x)),right:Math.max(...pp.map(p=>p.x)),top:Math.min(...pp.map(p=>p.y)),bottom:Math.max(...pp.map(p=>p.y))};
        const observed=liveState(obj.id);
        const reading=options.product?observed:observed==='ready'?(diagnostics.kind==='simulated'?'simulated ready':'reported ready'):observed;
        const fullText=(info.short||info.title)+(reading?' · '+reading:''),maxChars=Math.min(34,Math.floor((width-28)/6.35));
        const text=fullText.length>maxChars?fullText.slice(0,maxChars-1)+'…':fullText,labelW=Math.min(width-16,Math.max(50,text.length*6.35+12)),labelH=23;
        const candidates=[{x:anchor.x-labelW/2,y:bb.bottom+5},{x:anchor.x-labelW/2,y:bb.top-25},{x:bb.right+7,y:anchor.y-11},{x:bb.left-labelW-7,y:anchor.y-11}];
        for(let i=1;i<8;i++)candidates.push({x:anchor.x-labelW/2,y:bb.bottom+5+i*24});
        const boxes=objects.filter(o=>o.id!==obj.id).map(o=>{const q=o.points.map(project);return{x:Math.min(...q.map(p=>p.x)),y:Math.min(...q.map(p=>p.y)),w:Math.max(...q.map(p=>p.x))-Math.min(...q.map(p=>p.x)),h:Math.max(...q.map(p=>p.y))-Math.min(...q.map(p=>p.y))};});
        let best=null,bestCost=Infinity;
        for(let i=0;i<candidates.length;i++){
          let c={x:Math.max(6,Math.min(width-labelW-6,candidates[i].x)),y:Math.max(5,Math.min(height-labelH-5,candidates[i].y)),w:labelW,h:labelH};
          const overlap=(a,b)=>Math.max(0,Math.min(a.x+a.w,b.x+b.w)-Math.max(a.x,b.x))*Math.max(0,Math.min(a.y+a.h,b.y+b.h)-Math.max(a.y,b.y));
          const cost=taken.reduce((n,r)=>n+overlap(c,r)*20,0)+boxes.reduce((n,r)=>n+overlap(c,r)*1.8,0)+i*5;
          if(cost<bestCost){best=c;bestCost=cost;}
        }
        taken.push(best);
        const color=state.selected==='part:'+obj.id?'var(--hw-accent)':'var(--hw-edge)';
        labelMarkup+='<g data-part="'+obj.id+'"'+(observed?' data-live-state="'+observed+'"':'')+'><path class="scene-leader" d="M'+pt(anchor)+' L'+(best.x+best.w/2).toFixed(2)+','+(best.y+best.h/2).toFixed(2)+'"/><rect class="scene-label-bg" x="'+best.x.toFixed(2)+'" y="'+best.y.toFixed(2)+'" width="'+best.w.toFixed(2)+'" height="23" rx="3"/><text class="scene-label" x="'+(best.x+6).toFixed(2)+'" y="'+(best.y+15).toFixed(2)+'">'+esc(text)+'</text><line x1="'+(best.x+6).toFixed(2)+'" y1="'+(best.y+21).toFixed(2)+'" x2="'+(best.x+best.w-6).toFixed(2)+'" y2="'+(best.y+21).toFixed(2)+'" stroke="'+color+'" stroke-width="'+(state.selected==='part:'+obj.id?'2':'0')+'"/></g>';
      }
      scene.innerHTML='<title>Rotatable 3D hardware build schematic</title><desc>Physical components and active connections for '+esc(state.mode)+' mode. Labels and port locations are schematic; inspect a connection for its actual requirements.</desc><defs><clipPath id="'+(options.product?'vp5-product-clip':'vhs-scene-clip')+'"><rect width="'+width+'" height="'+height+'"/></clipPath></defs><g clip-path="url(#'+(options.product?'vp5-product-clip':'vhs-scene-clip')+')">'+grid+paint.join('')+hit.join('')+labelMarkup+'</g>';
      root.dataset.rendered='true';
    }
    function scheduleDraw(){if(!disposed&&!frameRequest)frameRequest=requestAnimationFrame(draw);}
    function manifest(){
      makeConnections();buildPartInfo();
      const b=catalog.boards[state.board];
      const components=Object.entries(partInfo).filter(([id])=>!['pc','vp3','gap'].includes(id)).map(([id,p])=>({instance_key:id,catalog_id:id==='board'?b.id:id==='battery'?catalog.batteries[state.battery].id:id==='speaker'?catalog.speaker.id:id==='lcd'?'espressif.lcd-sub3':'kit.'+id,model:p.title,dimensions_mm:p.dims||null,ports:id==='board'?b.ports:id==='battery'?catalog.batteries[state.battery].ports:[],manual_status:manual('part:'+id),geometry_verified:false}));
      const bindings={battery:[state.battery==='v25'?'always_on_output':'cell_lead',state.battery==='lipo'&&b.rawBattery?'battery':'power_usb'],speaker:['speaker','audio_input'],power:['usb_output','power_usb'],data:['usb_data','uart_usb'],charge:['usb_output',state.battery==='v25'?'side_charge_input':'cell_lead'],lcd:['lcd','subboard_connector'],camera:['camera','module_connector'],wireless:['wifi','device_api']};
      return {schema:'vp3.hardware-build.model.v1',catalog_version:1,build_id:state.buildId,name:state.name,exported_at:new Date().toISOString(),configuration:{board:state.board,battery:state.battery,speaker:state.speaker,lcd:state.lcd,camera:state.camera},components,connections:connections.map(c=>({id:c.id,from:{component:c.from,port:bindings[c.id]?.[0]||null},to:{component:c.to,port:bindings[c.id]?.[1]||null},required_module:c.blocked&&state.board==='s31'&&state.battery==='lipo'?'regulated_5v_charger_power_module':null,active_in_view:c.active,requirements:c.fields,compatibility:c.status,blocked:c.blocked,manual_status:manual('connection:'+c.id)})),device_binding:{device_id:null,installation_id:null,pairing:'not_started'},capabilities:{planned:b.capabilities.filter(k=>(k!=='camera.capture'||state.camera)&&(!['display.text','touch.actions'].includes(k)||state.lcd)),reported:null,verified:null,authorized:[],enabled:[],active:[]},sensor_permissions:{camera_capture:false,audio_capture:false,background_microphone:false},evidence:{source:'user_reported_build',live_hardware:false,certified:false},notes:['This build manifest is not a vp3.device.v1 wire message or an authenticated capability manifest.','No device credentials, pairing secrets or account tokens are stored.']};
    }
    if(options.product){
      state.mode='registered product';state.selected='part:controller';state.elevation=1;
      const observer=new ResizeObserver(scheduleDraw);observer.observe(scene);
      bindScene();
      return {
        update(device){diagnostics=device;draw();},
        inspect(id){select('part:'+id);},
        turn(delta){state.yaw+=delta;scheduleDraw();},
        destroy(){disposed=true;observer.disconnect();if(frameRequest)cancelAnimationFrame(frameRequest);}
      };
    }
    root.querySelectorAll('[data-preset]').forEach(btn=>btn.addEventListener('click',()=>{
      const screen=btn.dataset.preset==='screen';
      state={...state,buildId:uid(),name:screen?'VP3 screen and camera test':'VP3 audio test',board:screen?'s31':'lyrat',battery:screen?'v25':'lipo',speaker:true,lcd:screen,camera:screen,selected:'part:board',records:{},customComponents:[],yaw:-.36,elevation:.85,zoom:1,mode:'battery'};
      refresh();el('save-note').textContent='New private build · save it to your VP3 account';
    }));
    el('board').addEventListener('change',e=>{state.board=e.target.value;state.lcd=state.board==='s31';state.camera=state.board==='s31';state.selected='part:board';refresh();});
    el('battery').addEventListener('change',e=>{state.battery=e.target.value;state.selected='connection:battery';refresh();});
    el('mode').addEventListener('change',e=>{state.mode=e.target.value;state.selected=state.mode==='program'?'connection:data':state.mode==='charge'?(state.battery==='v25'||state.board!=='lyrat'?'connection:charge':'connection:power'):'connection:battery';refresh();});
    for(const id of['speaker','lcd','camera'])el(id).addEventListener('change',e=>{state[id]=e.target.checked;refresh();});
    el('custom-name').addEventListener('input',e=>{state.customName=e.target.value||'My board';refresh();});
    for(const id of['width','depth'])el('custom-'+id).addEventListener('change',e=>{const n=Number(e.target.value);state['custom'+id[0].toUpperCase()+id.slice(1)]=Number.isFinite(n)&&n>=10&&n<=200?n:null;refresh();});
    el('build-name').addEventListener('input',e=>{state.name=e.target.value;options.onChange?.();});
    el('inspect').addEventListener('change',e=>select(e.target.value));
    el('record-status').addEventListener('change',e=>{state.records[recordKey(state.selected)]=e.target.value;options.onChange?.();el('save-note').textContent='Build changed · save to VP3 to keep the update';});
    el('connections').addEventListener('click',e=>{const btn=e.target.closest('[data-connection]');if(btn)select('connection:'+btn.dataset.connection);});
    el('units').addEventListener('click',()=>{state.unit=state.unit==='in'?'mm':'in';setCatalogUI();renderInspector();});
    el('zoom').addEventListener('input',e=>{state.zoom=Number(e.target.value)/100;el('zoom-value').textContent=e.target.value+'%';scheduleDraw();});
    el('lift').addEventListener('input',e=>{state.lift=Number(e.target.value);el('lift-value').textContent=state.lift+'%';scheduleDraw();});
    el('angle').addEventListener('change',e=>{const views={oblique:[-.36,.85],top:[0,Math.PI/2-.01],front:[0,.12],rear:[Math.PI,.5]};[state.yaw,state.elevation]=views[e.target.value];scheduleDraw();});
    el('turn-left').addEventListener('click',()=>{state.yaw-=.3;scheduleDraw();});el('turn-right').addEventListener('click',()=>{state.yaw+=.3;scheduleDraw();});
    bindScene();
    function bindScene(){
    let drag=null,moved=false;
    scene.addEventListener('pointerdown',e=>{if(e.button!==0)return;drag={x:e.clientX,y:e.clientY,yaw:state.yaw,elevation:state.elevation,pointer:e.pointerId};moved=false;});
    scene.addEventListener('pointermove',e=>{
      if(!drag||e.pointerId!==drag.pointer)return;
      const dx=e.clientX-drag.x,dy=e.clientY-drag.y;
      if(Math.abs(dx)+Math.abs(dy)>5){moved=true;scene.classList.add('rotating');try{scene.setPointerCapture(e.pointerId);}catch{}}
      if(moved){state.yaw=drag.yaw+dx*.009;state.elevation=Math.max(.12,Math.min(1.54,drag.elevation+dy*.008));scheduleDraw();}
    });
    const end=e=>{if(!drag)return;drag=null;scene.classList.remove('rotating');try{scene.releasePointerCapture(e.pointerId);}catch{}};
    scene.addEventListener('pointerup',end);scene.addEventListener('pointercancel',end);scene.addEventListener('pointerleave',e=>{if(drag&&!scene.hasPointerCapture(e.pointerId))end(e);});
    scene.addEventListener('click',e=>{if(moved){moved=false;return;}const p=e.target.closest('[data-part]'),w=e.target.closest('[data-wire]');if(p&&partInfo[p.dataset.part])select('part:'+p.dataset.part);else if(w)select('connection:'+w.dataset.wire);});
    }
    const resizeObserver=new ResizeObserver(scheduleDraw);resizeObserver.observe(el('scene'));
    function draft(){return {name:state.name,configuration:{board:state.board,battery:state.battery,speaker:state.speaker,lcd:state.lcd,camera:state.camera,custom_name:state.customName,custom_width_mm:state.customWidth,custom_depth_mm:state.customDepth,component_records:JSON.parse(JSON.stringify(state.records)),custom_components:JSON.parse(JSON.stringify(state.customComponents||[]))}};}
    const liveTimer=setInterval(()=>{if(diagnostics&&!disposed){renderInspector();scheduleDraw();}},1000);
    const api={getManifest:manifest,getDraft:draft,getId:()=>state.buildId,
      setDiagnostics:(value,serverTime)=>{diagnostics=value?JSON.parse(JSON.stringify(value)):null;diagnosticEpoch=Date.parse(serverTime||'');diagnosticMono=performance.now();renderInspector();if(frameRequest)cancelAnimationFrame(frameRequest);draw();},
      inspectComponent:id=>{const part=componentPart[id];if(part&&partInfo[part])select('part:'+part);},
      setDraft:(value,id)=>{const c=value.configuration;state={...state,buildId:id,name:value.name,board:c.board,battery:c.battery,speaker:c.speaker,lcd:c.lcd,camera:c.camera,customName:c.custom_name,customWidth:c.custom_width_mm,customDepth:c.custom_depth_mm,records:{...(c.component_records||{})},customComponents:JSON.parse(JSON.stringify(c.custom_components||[])),selected:'part:board'};refresh();},
      setCustomComponents:items=>{state.customComponents=JSON.parse(JSON.stringify(items));refresh();},
      render:draw,destroy:()=>{disposed=true;diagnostics=null;clearInterval(liveTimer);resizeObserver.disconnect();if(frameRequest)cancelAnimationFrame(frameRequest);}};
    root.vp3BuildExplorer=api;refresh();return api;
  }};
})();
