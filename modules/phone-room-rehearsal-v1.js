import {createRoomCapture,studioRig} from './phone-room-capture-v1.js';

// The offline lab contains synthetic images only. A saved result from the matching
// HomeServer run is available after the full capture exercise. No device bridge.
(() => {
  'use strict';
  const root=document.getElementById('scan');
  if(!root)return;
  const W=960,H=720,N=15;
  const hints=[
    'Start across from the desk. Include all four floor markers.',
    'Look down toward the chair from the right.',
    'Face the desk from a higher angle.',
    'Move lower to see the back of the chair.',
    'Include the sofa and desk in the same view.',
    'Face the window with the table in front of you.',
    'Look past the chair toward the sofa.',
    'Include the empty corner beside the sofa.',
    'Look across the chair toward the open floor.',
    'Face the doorway from beside the coffee table.',
    'Take a low view across the floor markers.',
    'Look down between the table and the desk.',
    'Include the doorway and all four markers.',
    'Take a wider view of the window and desk.',
    'Look past the right side of the desk toward the window.'
  ];
  const png=s=>typeof s==='string'&&s.length<6000000&&s.startsWith('data:image/png;base64,iVBORw0KGgo')&&
    !/[^A-Za-z0-9+/=]/.test(s.slice(22));
  let fixture;
  try{
    fixture=JSON.parse(document.getElementById('fixture').textContent);
    if(!Array.isArray(fixture.frames)||fixture.frames.length!==N||!fixture.frames.every(png))throw Error();
  }catch{
    root.textContent='The Studio 01 practice images are unavailable. The scan is closed.';
    return;
  }

  const paths={
    mark:'M12 2 22 7.6V16.4L12 22 2 16.4V7.6ZM2 7.6 12 13 22 7.6M12 22V13M7 19.2V10.3L17 4.8M7 4.8 17 10.3V19.2',
    arrow:'M4 12H20M13 5L20 12 13 19',
    lock:'M7 10V7A5 5 0 0 1 17 7V10M5 10H19V21H5ZM12 14V17',
    camera:'M3 8H7L9 5H15L17 8H21V20H3ZM15.5 13.5A3.5 3.5 0 1 1 8.5 13.5A3.5 3.5 0 1 1 15.5 13.5',
    account:'M4 21Q4 14 12 14T20 21M16 7A4 4 0 1 1 8 7A4 4 0 1 1 16 7',
    home:'M3 4H21V10H3ZM3 14H21V20H3ZM7 7H8M7 17H8',
    clock:'M21 12A9 9 0 1 1 3 12A9 9 0 1 1 21 12M12 7V12L15 14',
    floor:'M2 12 12 6 22 12 12 18ZM7 9 17 15M7 15 17 9',
    scan:'M3 8V3H8M16 3H21V8M21 16V21H16M8 21H3V16M6 12H18',
    check:'M4 12 10 18 20 6',
    play:'M6 3 20 12 6 21Z'
  };
  const icon=key=>'<svg aria-hidden="true" viewBox="0 0 24 24"><path d="'+paths[key]+'"/></svg>';
  // A decorative grid and unmeasured sample blocks. Never drawn from a camera.
  function diagram(){
    const xy=([x,y,z])=>[300+(x-y)*40,170+(x+y)*19-z*37].join(',');
    const poly=(points,kind)=>'<polygon class="'+kind+'" points="'+points.map(xy).join(' ')+'"/>';
    const box=(x,y,z,a,b,c)=>{
      const p=[[x,y,z],[x+a,y,z],[x+a,y+b,z],[x,y+b,z]];
      const t=p.map(([i,j])=>[i,j,z+c]);
      return poly([p[2],p[3],t[3],t[2]],'left')+poly([p[1],p[2],t[2],t[1]],'right')+poly(t,'top');
    };
    let grid='';
    for(let i=0;i<=5;i++){
      grid+='<polyline points="'+[[i,0,0],[i,5,0],[0,5,0],[5,5,0],[5,i,0],[0,i,0]].map(xy).join(' ')+'"/>';
    }
    return '<svg aria-hidden="true" class="blueprint" viewBox="0 0 600 420">'+
      '<g class="guides"><path d="M0 122 600 407 M0 27 600 312 M0 217 600 502 M0 407 600 122 M0 312 600 27 M0 502 600 217"/>'+
      '<ellipse cx="300" cy="262" rx="259" ry="125"/></g>'+
      box(0,0,-.18,5,5,.18)+'<g class="grid">'+grid+'</g>'+
      box(0,0,0,5,.08,3)+box(0,0,0,.08,5,3)+
      '<path class="window" d="M145 152 250 102V162L145 212ZM197 127V187M145 182 250 132"/>'+
      box(.53,2.1,0,1.04,2.5,.53)+box(.42,2.1,.53,.23,2.5,.64)+
      box(.4,2.04,.53,1.18,.22,.28)+box(.4,4.39,.53,1.18,.22,.28)+
      box(1.7,.52,0,.14,.98,.91)+box(4.12,.52,0,.14,.98,.91)+
      box(1.59,.43,.91,2.8,1.17,.12)+box(2.28,.63,1.03,1.43,.09,.82)+
      box(2.22,2.54,0,1.15,1.22,.55)+box(2.08,2.4,.55,1.43,1.5,.09)+
      '<path class="beam" d="M100 198 300 103 500 198 300 293Z"/>'+
      '<g class="points"><circle cx="100" cy="198" r="4"/><circle cx="500" cy="198" r="4"/>'+
      '<circle cx="300" cy="293" r="4"/><circle cx="300" cy="103" r="4"/></g></svg>';
  }
  const steps=['Destination','Handoff','Capture','Review'];
  root.innerHTML='<header><strong>'+icon('mark')+'VP3</strong><span>Agent Eyes</span>'+
    '<small>'+icon('lock')+'Offline rehearsal</small></header>'+
    '<div class="intro"><h1>Studio 01 <span>Room scan</span></h1><time id="timer"></time></div>'+
    '<ol>'+steps.map((s,i)=>'<li><b>'+(i+1)+'</b>'+s+'</li>').join('')+'</ol>'+
    '<div class="work"><figure><div id="plate"></div><figcaption id="legend"></figcaption></figure>'+
    '<section aria-labelledby="heading"><h2 id="heading" tabindex="-1"></h2>'+
    '<p id="prompt" aria-live="polite"></p><div id="details"></div><div id="actions"></div></section></div>'+
    '<footer>Only synthetic views are used. No access to your camera, microphone or location.</footer>';
  const get=id=>root.querySelector('#'+id);
  const plate=get('plate'),legend=get('legend'),actions=get('actions'),details=get('details');
  let epoch=0,grant=null,session=null,started=0,clock=null,decoding=null;
  let unlock=null;
  // This protects cooperating tabs on one origin only. It conveys no
  // native camera ownership or authorization to start a device.
  function claim(now){
    return new Promise((resolve,reject)=>{
      navigator.locks.request('vp3.studio01.practice-camera',{ifAvailable:true},lock=>{
        if(!lock||now!==epoch||document.hidden){resolve(false);return;}
        return new Promise(release=>{
          unlock=release;
          resolve(true);
        });
      }).catch(reject);
    });
  }
  function relinquish(){
    unlock?.();
    unlock=null;
  }
  const accepted=new Set(),skipped=new Set();
  let next=0,working=false,last=null,phase=0;
  const picture=document.createElement('canvas');
  picture.setAttribute('role','img');
  picture.setAttribute('aria-label','Practice view after the two privacy masks');
  function button(id,label,fn,style='',glyph=''){
    const b=document.createElement('button');
    b.id=id;
    b.className=style;
    b.type='button';
    b.textContent=label;
    if(glyph)b.insertAdjacentHTML('beforeend',icon(glyph));
    const now=epoch;
    b.onclick=()=>{if(b.isConnected&&now===epoch&&(!grant||checkTime()))fn();};
    actions.append(b);
    return b;
  }
  function panel(step,title,prompt,focus=true){
    phase=step;
    root.querySelectorAll('ol li').forEach((li,i)=>{
      li.className=i<step?'done':'';
      if(i===step)li.setAttribute('aria-current','step');
      else li.removeAttribute('aria-current');
      li.firstChild.innerHTML=i<step?icon('check'):String(i+1);
    });
    get('heading').textContent=title;
    if(focus)get('heading').focus({preventScroll:true});
    get('prompt').textContent=prompt;
    details.replaceChildren();
    actions.replaceChildren();
  }
  function facts(items){
    const list=document.createElement('dl');
    for(const [symbol,key,value] of items){
      const label=document.createElement('dt'),data=document.createElement('dd');
      label.innerHTML=icon(symbol);
      label.append(key);
      data.textContent=value;
      list.append(label,data);
    }
    details.append(list);
  }
  function standby(message){
    plate.innerHTML=diagram();
    legend.innerHTML=icon('mark')+'Example layout';
    const span=document.createElement('span');
    span.textContent=message;
    legend.append(span);
  }
  function shutdown(){
    ++epoch;
    const active=session;
    session=null;
    grant=null;
    clearInterval(clock);
    get('timer').textContent='';
    decoding?.removeAttribute('src');
    decoding=null;
    picture.width=picture.height=0;
    plate.querySelector('img')?.removeAttribute('src');
    plate.replaceChildren();
    legend.replaceChildren();
    last=null;
    accepted.clear();
    skipped.clear();
    next=0;
    working=false;
    active?.close();
    relinquish();
  }
  function start(message=''){
    shutdown();
    standby('Camera off');
    panel(0,'Confirm the destination',message||'Map the sample room using 15 synthetic views. Nothing leaves this tab.',!!message);
    facts([['account','Account','Studio 01'],['account','Profile','Owner'],['home','Trusted destination','HomeServer R7 · Lab'],
      ['scan','Purpose','Room mapping'],['clock','Retention','Temporary · 5 min max']]);
    button('approve','Approve lab destination',handoff,'primary','arrow');
  }
  const cancelled=()=>start('Practice scan cleared. Your saved room is unchanged.');
  const expired=()=>start('The scan expired or was interrupted. Start again to take fresh views.');
  const cancel=()=>button('cancel','Cancel and clear',cancelled,'quiet');
  function checkTime(){
    if(!grant)return false;
    const now=Date.now(),left=Math.min(grant.expiresAt-now,300000-(performance.now()-started));
    if(now<grant.issuedAt||left<=0||document.hidden){
      expired();
      return false;
    }
    const seconds=Math.ceil(left/1000);
    get('timer').textContent=Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0')+' left';
    return true;
  }
  function handoff(){
    if(document.hidden)return;
    const issuedAt=Date.now();
    started=performance.now();
    grant=Object.freeze({account:'Studio01',profile:'Owner',home:'R7Lab',device:'StudioPhone',revision:'sample1',
      lens:'studio-rear',purpose:'room-scan',retention:'temporary',route:'fixture',issuedAt,expiresAt:issuedAt+300000,
      token:'rehearsal-'+issuedAt+'-'+epoch});
    clock=setInterval(checkTime,500);
    if(!checkTime())return;
    standby('Awaiting handoff');
    panel(1,'Hand off the practice camera','Release the simulated Tracky session before starting a private scan.');
    facts([['camera','Source','Simulated rear lens'],['scan','Sharing and analysis','Off'],['clock','Temporary views','In memory only']]);
    button('release','Release and start scan',open,'primary','camera');
    cancel();
  }
  async function open(){
    const now=epoch;
    get('release').disabled=true;
    try{
      const claimed=await claim(now);
      if(now!==epoch||!checkTime())return;
      if(!claimed){
        start('Another tab is using the practice camera. Close that scan and approve a new one.');
        return;
      }
      const prior={readyState:'live'};
      session=createRoomCapture({grant,current:()=>grant,rig:studioRig(W,H),previous:()=>prior,
        load:()=>({}),reset:()=>{if(now===epoch)expired();}});
      prior.readyState='ended';
      await session.open({approved:true,handoff:true});
      if(now!==epoch||!checkTime())return;
      standby('Ready for view 1');
      capture();
    }catch{
      if(now===epoch)start('The practice camera is unavailable. No view was kept.');
    }
  }
  function capture(){
    const done=accepted.size===N;
    const gap=next===N&&!done;
    const missing=gap?skipped.values().next().value:next;
    const heading=gap?'View '+(missing+1)+' is unknown':'View '+(next+1)+' of '+N;
    panel(2,done?'All views checked':heading,done?
      'You can now inspect the recorded result from the protected HomeServer test.':hints[missing],!working);
    const meters=document.createElement('div');
    meters.className='meters';
    for(const [key,name,on] of [['camera','Camera',done?'Released':'Fresh frame'],['quality','Image quality','Clear'],
      ['floor','Floor alignment','Aligned'],['coverage','Coverage',accepted.size+' / '+N]]){
      const card=document.createElement('div');
      const value=document.createElement('b');
      value.textContent=last?.[key]?on:last?'Check view':key==='camera'?'Ready':key==='coverage'?'0 / 15':'Pending';
      if(last?.[key])value.className='ok';
      card.append(name,value);
      meters.append(card);
    }
    const progress=document.createElement('div');
    progress.className='progress';
    progress.setAttribute('aria-label',accepted.size+' accepted views, '+skipped.size+' skipped');
    progress.innerHTML=Array.from({length:N},(_,i)=>accepted.has(i)?'<i class="ok"></i>':skipped.has(i)?'<i class="gap"></i>':'<i></i>').join('');
    details.append(meters,progress);
    if(done)button('review','Review recorded fit',review,'primary','arrow');
    else if(gap){
      button('retake','Take missing view',()=>take(false,missing),'primary','camera');
      button('finish','Finish with unknowns',unknown);
    }
    else if(working)button('pause','Pause after this view',()=>{working=false;get('pause').disabled=true;});
    else{
      button('take','Take next view',()=>take(false),'primary','camera');
      if(next<N-1)button('run','Run remaining views',()=>take(true),'','play');
      button('skip','Skip as unknown',()=>{skipped.add(next++);capture();},'quiet');
    }
    cancel();
  }
  function unknown(){
    const missing=skipped.size;
    shutdown();
    standby('Incomplete set');
    panel(2,missing+(missing===1?' view':' views')+' left unknown','This fit requires all 15 views. Temporary captures were cleared. Your saved room is unchanged.');
    button('restart','Start again',()=>start(),'primary','arrow');
  }
  async function decode(source,now){
    const img=decoding=new Image();
    const scratch=document.createElement('canvas');
    try{
      img.src=source;
      await img.decode();
      if(now!==epoch||!checkTime())return;
      if(img.naturalWidth!==W||img.naturalHeight!==H)throw Error();
      scratch.width=W;
      scratch.height=H;
      const ctx=scratch.getContext('2d',{willReadFrequently:true});
      ctx.drawImage(img,0,0);
      return ctx.getImageData(0,0,W,H).data;
    }finally{
      scratch.width=scratch.height=0;
      img.removeAttribute('src');
      if(decoding===img)decoding=null;
    }
  }
  async function take(run,retake=null){
    const now=epoch;
    working=run;
    if(run)capture();
    else for(const b of actions.children)if(b.id!=='cancel')b.disabled=true;
    try{
      do{
        if(!session.valid()||now!==epoch)return;
        const index=retake??next;
        const pixels=await decode(fixture.frames[index],now);
        if(!pixels)return;
        try{
          if(now!==epoch||!checkTime())return;
          const result=session.frame({width:W,height:H,pixels,index,registered:true,at:Date.now(),
            masks:[[0,0,48,24],[912,0,48,24]]},{keep:true});
          if(now!==epoch||!checkTime())return;
          if(!result.accepted||result.counts!==accepted.size+1||!result.camera||!result.floor||!result.quality||!result.coverage)
            throw Error();
          if(!accepted.size){
            picture.width=W;
            picture.height=H;
            plate.replaceChildren(picture);
          }
          picture.getContext('2d').putImageData(new ImageData(result.pixels,W,H),0,0);
          last={camera:result.camera,floor:result.floor,quality:result.quality,coverage:result.coverage};
        }finally{pixels.fill(0);}
        accepted.add(index);
        skipped.delete(index);
        if(retake===null)++next;
        legend.innerHTML=icon('lock')+'Masked view '+(index+1)+'<span>2 protected regions</span>';
        if(next===N)working=false;
        if(accepted.size===N){
          if(!session.release()||now!==epoch)return;
          relinquish();
        }
        capture();
        if(!working)return;
        await new Promise(resolve=>setTimeout(resolve,170));
        if(now!==epoch||!checkTime())return;
        if(!working){capture();return;}
      }while(next<N);
    }catch{
      if(now===epoch)start('View '+((retake??next)+1)+' failed its checks. The scan was cleared.');
    }
  }
  function review(){
    if(accepted.size!==N||!checkTime()||!session.valid())return;
    const data=fixture.candidate;
    if(!png(data?.image)||!Array.isArray(data.shell)||data.shell.length!==3||
        !data.shell.every(n=>Number.isFinite(n)&&n>0&&n<100)||data.objects!==5||
        typeof data.receipt!=='string'||!/^[a-f\d]{12,64}$/i.test(data.receipt)){
      start('The recorded fit is unavailable. No preview was kept.');
      return;
    }
    // Retire the camera and temporary pixels. Review cannot restart the clock.
    const scope=grant;
    shutdown();
    grant=scope;
    if(!checkTime())return;
    clock=setInterval(checkTime,500);
    const now=epoch;
    const img=new Image();
    img.alt='Recorded perspective of the room and five fitted objects';
    img.onerror=()=>{if(now===epoch)start('The recorded image could not be opened.');};
    img.src=data.image;
    plate.replaceChildren(img);
    legend.innerHTML=icon('mark')+'Recorded lab fit<span>5 objects</span>';
    const [width,height,depth]=data.shell.map(n=>n.toFixed(2)+' m');
    const summary=()=>facts([['floor','Width',width],['floor','Depth',depth],['floor','Height',height],
      ['check','Test receipt',data.receipt.slice(0,12)]]);
    panel(3,'Review the room','The lab fitted the same 15 masked views earlier. Your practice captures are cleared.');
    summary();
    button('keep','Keep preview in this tab',()=>{
      panel(3,'Preview kept','The preview closes when cleared, hidden or expired. Your saved room is unchanged.');
      summary();
      button('clear','Clear preview',cancelled,'primary');
    },'primary','check');
    button('discard','Discard preview',cancelled);
  }
  function conceal(){
    if(phase!==0)start('The rehearsal closed when this page was hidden. Start again to continue.');
  }
  document.addEventListener('visibilitychange',()=>{if(document.hidden)conceal();},true);
  document.addEventListener('freeze',conceal,true);
  window.addEventListener('pagehide',conceal,true);
  start();
})();
