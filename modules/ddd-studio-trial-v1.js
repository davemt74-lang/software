// DDD Studio 01. The ordinary Cloud entry has no owner port or sensor permissions.
const version=new URL(import.meta.url).search;
const [{verifyStudio01,createStudioDraft},{replayStudio,approveStudio},{roomView}]=await Promise.all([
 import('./ddd-studio-reference-v1.js'+version),
 import('./ddd-studio-replay-v1.js'+version),
 import('./ddd-room-view-v1.js'+version)
]);

// Only the observation generator knows the selected demonstration. The evaluator
// receives numeric readings, never a scenario name or an expected decision.
function observations(base,scene){
 const shift=scene==='camera'?.20:0;
 return [0,1].map(seq=>{
  const positions={};
  for(const id of ['desk','monitorLeft','monitorRight']){
   if(scene==='monitor'&&id==='monitorRight')continue;
   const [x,y,z]=base.objects[id].position;
   positions[id]=[x+shift+(scene==='desk'?.20:0),y,z];
  }
  return {seq,timeMs:seq*100,landmarks:{nw:[shift,0,0],ne:[shift,0,0],sw:[shift,0,0]},positions};
 });
}

const controls=`
<aside aria-label="Room checks">
 <div class="intro"><h2>What changed?</h2><p>Try a simulated observation. Each check starts from the original room.</p></div>
 <div class="cases" role="group" aria-label="Simulated observations">
  <button data-case="desk" aria-pressed="false"><svg viewBox="0 0 24 24"><path d="M2 12h20v3H2zM4 15v6m16-6v6M6 6h12m-4-4 4 4-4 4"/></svg><span>Move desk</span></button>
  <button data-case="camera" aria-pressed="false"><svg viewBox="0 0 24 24"><path d="M3 7h4l2-3h6l2 3h4v13H3z"/><circle cx="12" cy="13" r="4"/></svg><span>Bump camera</span></button>
  <button data-case="monitor" aria-pressed="false"><svg viewBox="0 0 24 24"><path d="M3 3l18 18M8 4h13v12m-5 1H3V7m9 10v4m-5 0h10"/></svg><span>Cover monitor</span></button>
 </div>
 <div class="review">
  <div role="status" aria-atomic="true"><strong></strong><p></p></div>
  <button id="apply" hidden>Apply to draft</button>
  <button id="compare" hidden>Show original</button>
 </div>
 <button id="discard" hidden>Reset trial</button>
 <p class="footnote">Closing discards this draft. The sample stays unchanged.</p>
</aside>`;

function review(root,base,show,guard){
 const $=s=>root.querySelector(s);
 const aside=$('aside'),buttons=aside.querySelectorAll('[data-case]');
 const apply=$('#apply'),compare=$('#compare'),discard=$('#discard');
 let draft,result,original;
 function message(title,detail,tone=''){
  aside.dataset.tone=tone;
  $('aside strong').textContent=title;
  $('aside [role=status] p').textContent=detail;
 }
 function reset(selected=null){
  draft=createStudioDraft(base);
  result=null;
  original=true;
  for(const b of buttons)b.setAttribute('aria-pressed',String(b===selected));
  apply.hidden=compare.hidden=true;
  discard.hidden=!selected;
  show(base,'Original sample');
  message('Sample verified','21 room objects · 6 obstacles · 53 joints');
 }
 for(const button of buttons)button.onclick=()=>{
  if(!guard())return;
  reset(button);
  result=replayStudio(draft,observations(base,button.dataset.case));
  switch(result.decision){
   case 'propose':
    message('Desk moved '+Math.round(result.proposal.delta[0]*100)+' cm right',
     'Move the desk and its six attached items together? The chair stays put.');
    apply.hidden=false;break;
   case 'realign':
    message('Alignment paused','Three fixed points shifted together. Check the camera before placing objects.','attention');break;
   case 'unresolved':
    message('Right monitor out of view','Only the left screen is visible. Both monitors stay in the room.','attention');break;
   default:message('No change applied',result.reason,'attention');
  }
 };
 function present(){
  original=!original;
  show(original?base:draft,original?'Original sample':'Private draft');
  compare.textContent=original?'Show draft':'Show original';
  message(original?'Original position':'Applied to draft',original?
   'The approved sample is unchanged. Switch back to compare.':
   'Desk and six items moved 20 cm right. The chair stayed in place.');
 }
 apply.onclick=()=>{
  if(!guard()||apply.hidden)return;
  apply.hidden=true;
  draft=approveStudio(draft,result);
  compare.hidden=false;
  present();
  compare.focus({preventScroll:true});
 };
 compare.onclick=()=>{if(guard()&&!compare.hidden)present()};
 discard.onclick=()=>{
  if(!guard())return;
  reset();
  buttons[0].focus({preventScroll:true});
 };
 reset();
 return ()=>!original;
}

export async function openStudioTrial({signal,asset,valid,ownerPort=null}){
 if(!valid())return;
 const dlg=document.createElement('dialog'),holder=document.createElement('div');
 dlg.setAttribute('aria-label','Studio 01 sample room');
 dlg.style.cssText='padding:0;margin:auto;width:100vw;height:100dvh;max-width:100%;max-height:100%;border:none;overflow:hidden;background:#080f19;color:#eff7ff';
 holder.style.height='100%';
 dlg.append(holder);
 const root=holder.attachShadow({mode:'open'});
 const life=new AbortController(),local=life.signal;
 let resolve,interval,timeout,editor;
 const closed=new Promise(done=>{resolve=done});
 function close(){
  if(local.aborted)return;
  clearInterval(interval);clearTimeout(timeout);
  life.abort();
  root.replaceChildren();
  dlg.close();dlg.remove();resolve();
 }
 function guard(){
  if(local.aborted)return false;
  if(!valid()||!dlg.open||!dlg.isConnected){close();return false}
  return true;
 }
 function status(message){
  root.innerHTML=`<div style="display:grid;place-content:center;justify-items:center;gap:20px;height:100%;font:16px/1.45 system-ui;text-align:center;padding:0 20px">
   <div role="status"></div><button style="background:#67efcb;color:#06342b;border:0;border-radius:9px;padding:12px 20px;font:600 14px system-ui;cursor:pointer">Close</button></div>`;
  root.querySelector('[role=status]').textContent=message;
  root.querySelector('button').onclick=close;
 }
 status('Checking the Studio 01 sample…');
 signal.addEventListener('abort',close,{signal:local,once:true});
 window.addEventListener('pagehide',close,{signal:local});
 dlg.addEventListener('keydown',e=>{if(e.key==='Escape')e.stopPropagation()},{signal:local});
 function dismiss(){ if(!editor||editor.dismiss())close() }
 dlg.addEventListener('cancel',e=>{e.preventDefault();dismiss()},{signal:local});
 dlg.addEventListener('close',close,{signal:local});
 document.body.append(dlg);
 try{dlg.showModal()}catch(e){close();throw e}
 interval=setInterval(guard,200);
 timeout=setTimeout(close,20000);
 try{
  const read=async(path,type)=>{
   const response=await fetch(asset(path),{signal:local,mode:'same-origin',redirect:'error'});
   if(!response.ok)throw Error('Unavailable');
   return response[type]();
  };
  const [data,style]=await Promise.all([
   read('assets/ddd-room-v1/studio.glb','arrayBuffer'),read('modules/ddd-studio-trial-v1.css','text')
  ]);
  if(!guard())return;
  const file=new Uint8Array(data);
  const base=await verifyStudio01(file);
  if(!guard())return;
  const show=roomView(root,file,[],local,close,null,null,base);
  const sheet=document.createElement('style');
  sheet.textContent=style;
  root.append(sheet);
  root.querySelector('.file').insertAdjacentHTML('afterbegin','<span class="simulated">Simulation</span>');
  root.querySelector('.screen').insertAdjacentHTML('beforeend',controls);
  const moved=review(root,base,show,guard);
  const entry=document.createElement('button');
  entry.id='editRoom';entry.textContent='Edit room';
  root.querySelector('#backBtn').before(entry);
  root.querySelector('#backBtn').onclick=dismiss;
  entry.onclick=async()=>{
   if(!guard()||entry.disabled)return;
   entry.disabled=true;
   try{
    const [api,css]=await Promise.all([import('./ddd-studio-editor-v1.js'+version),
     read('modules/ddd-studio-editor-v1.css','text')]);
    if(!guard())return;
    sheet.textContent+='\n'+css;
    editor=await api.editRoom({root,show,base,file,signal:local,guard,close,ownerPort,moved:moved()});
   }catch{
    if(guard()){entry.disabled=false;entry.textContent='Retry editor';
     if(ownerPort)close()}
   }
  };
  root.querySelector('[data-case]').focus({preventScroll:true});
  if(ownerPort)await entry.onclick();
 }catch{
  if(guard())status('Studio 01 could not be verified or displayed. Check the original sample and reload over HTTPS.');
 }finally{clearTimeout(timeout)}
 return closed;
}
