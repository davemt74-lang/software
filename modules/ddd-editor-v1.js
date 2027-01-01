const {humanRig,mixPose,sequence}=await import('./ddd-rig-v1.js'+new URL(import.meta.url).search);
const {bodyController}=await import('./ddd-body-v1.js'+new URL(import.meta.url).search);

const views={'Front':[0,0],'Three-quarter':[40,6],'Left':[90,0],'Back':[180,0],'Right':[-90,0],'Overhead':[0,90],'Below':[0,-90]};
const rad=Math.PI/180;
const clamp=(x,a,b)=>Math.max(a,Math.min(b,x));
const label=name=>{
 const [joint,side]=name.split('.');
 return (side==='L'?'Left ':side==='R'?'Right ':'')+({UpperArm:'shoulder',Forearm:'elbow',Hand:'wrist',Middle2:'hand',Thigh:'hip',Shin:'knee',Foot:'ankle',Toe:'foot',Spine1:'Waist',Hips:'Pelvis'}[joint]||joint);
};
const plainKey=k=>({...k,pose:Array.from(k.pose)});
const pack=keys=>JSON.stringify({format:'vp3.poses.1',keys:keys.map(plainKey)});
export function unpack(text,rest){
 if(!text||text.length>1600000)throw Error('Unrecognized file');
 const doc=JSON.parse(text);
 if(doc?.format!=='vp3.poses.1'||!Array.isArray(doc.keys)||doc.keys.length>120)throw Error('Wrong format');
 return doc.keys.map(k=>{
  if(!Array.isArray(k.pose)||k.pose.length!==rest.length||!k.pose.every(x=>Number.isFinite(x)&&Math.abs(x)<4)||
   !Number.isFinite(k.ms)||k.ms<100||k.ms>10000||typeof k.name!=='string')throw Error('Invalid pose');
  const p=Float32Array.from(k.pose);
  for(let j=0;j<p.length;j+=7){
   if(j!==7)p.set(rest.subarray(j,j+3),j);
   if(Math.abs(1-Math.hypot(...p.slice(j+3,j+7)))>.003)throw Error('Invalid rotation');
  }
  return {pose:p,name:k.name.slice(0,32),ms:Math.round(k.ms),smooth:k.smooth!==false};
 });
}
// Browser drafts never grant protection. Keep the portable pose file free of
// receipt, profile and queue metadata. An older owner file is read-only input.
const poseRig='ddd-human-v1';
const inTab=new WeakMap();
function warnDraftLoss(event){event.preventDefault();event.returnValue=true}
function keepInTab(storage,draft){
 let held=inTab.get(storage.account);
 if(!held){
  held=new Map();
  inTab.set(storage.account,held);
  held.warn=event=>warnDraftLoss(event);
  window.addEventListener('beforeunload',held.warn);
 }
 held.set(storage.scoped,draft);
}
function recoverInTab(storage){
 const held=inTab.get(storage.account);
 if(!held?.has(storage.scoped))return null;
 const draft=held.get(storage.scoped);
 held.delete(storage.scoped);
 if(!held.size){
  window.removeEventListener('beforeunload',held.warn);
  inTab.delete(storage.account);
 }
 return draft;
}
function poseDraftStore({owner,agent,embedded,live,scope},rest){
 const account=embedded?window.STONEFELLOW_CHAT:window;
 const profile=embedded?account?.profileId:null;
 const bound=Number.isSafeInteger(owner)&&owner>0&&Number.isSafeInteger(agent)&&agent>=0;
 const valid=()=>!scope.signal.aborted&&(!embedded||Boolean(bound&&account&&account===window.STONEFELLOW_CHAT&&live()&&
  Number(account.userId)===owner&&Number(account.agentId)===agent&&account.profileId===profile&&
  (profile==null||Number.isSafeInteger(profile)&&profile>0)));
 const principal=embedded?{owner,agent,profile:profile??null,rig:poseRig}:{owner:0,agent:0,profile:null,rig:poseRig};
 const primary=embedded?'vp3.poses.v1:'+owner:'vp3.poses.standalone.v1';
 const scoped=primary+':agent:'+principal.agent+(profile==null?'':':profile:'+profile);
 const isOwner=!embedded||profile==null&&(account?.mainFeedDestination?.agent_id===agent||
  (account&&!('mainFeedDestination' in account)&&account.mainFeedConversationId>0));
 const matches=meta=>meta&&Object.entries(principal).every(([k,v])=>meta[k]===v);
 let target=scoped,baseline=null,legacy=null,revision=0,blocked=false;
 let keys=[],state='empty';
 const read=key=>localStorage.getItem(key);
 try{
  if(!valid())throw Error();
  baseline=read(scoped);
  if(baseline===null&&isOwner){
   const original=read(primary);
   if(original===null)target=primary;
   else{
    const meta=JSON.parse(original).localDraft;
    if(matches(meta)){target=primary;baseline=original}
    else if(meta===undefined){
     legacy=original;keys=unpack(original,rest);state='legacy';
    }
   }
  }
  if(baseline!==null){
   const meta=JSON.parse(baseline).localDraft;
   if(!matches(meta)||!Number.isSafeInteger(meta.revision)||meta.revision<1||typeof meta.pending!=='boolean')throw Error();
   keys=unpack(baseline,rest);revision=meta.revision;state=meta.pending?'pending':'draft';
  }
 }catch{blocked=true;state='locked'}
 const changed=()=>read(target)!==baseline||(legacy!==null&&read(primary)!==legacy);
 async function write(json,pending){
  // A check followed by setItem alone can lose a simultaneous edit in another tab.
  // If exclusive access is unavailable, keep the unsaved document for export.
  if(blocked||!valid())return 'locked';
  try{
   if(!navigator.locks?.request)return 'error';
   return await navigator.locks.request(primary,{mode:'exclusive'},()=>{
    if(!valid())return 'locked';
    if(changed())return 'conflict';
    const next=revision+1;
    if(!Number.isSafeInteger(next))return 'error';
    const doc=JSON.parse(json);
    doc.localDraft={...principal,revision:next,pending};
    const value=JSON.stringify(doc);
    unpack(value,rest);
    localStorage.setItem(target,value);
    if(read(target)!==value)return 'error';
    baseline=value;revision=next;
    return pending?'pending':'draft';
   });
  }catch{return 'error'}
 }
 return {account,scoped,keys,state,write,valid,changed,watch:key=>key===null||key===target||legacy!==null&&key===primary,
  baseline:()=>baseline,legacy};
}
function download(blob,name){
 const a=document.createElement('a');a.href=URL.createObjectURL(blob);a.download=name;a.click();
 setTimeout(()=>URL.revokeObjectURL(a.href),30000);
}
const playIcon='<svg viewBox="0 0 24 24"><path d="M6 3v18l15-9z" fill="currentColor"/></svg>';
const pauseIcon='<svg viewBox="0 0 24 24"><path d="M7 4v16m10-16v16" stroke-width="5"/></svg>';
const eyeIcon='<svg viewBox="0 0 24 24"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
// These are real startup milestones, not estimates of bytes or time left.
// Use the same indicators for the dashboard and its shadow-DOM editor.
export function startupMeters(container){
 const meters=document.createElement('div');
 meters.className='pose-meters';
 container.prepend(meters);
 function make(name,steps){
  const item=document.createElement('div'),title=document.createElement('strong');
  const label=document.createElement('span'),bar=document.createElement('progress');
  item.className='pose-meter';
  title.textContent=name;
  bar.setAttribute('aria-label',name+' startup');
  bar.max=steps.length;
  item.append(title,label,bar);meters.append(item);
  return (stage,detail)=>{
   item.hidden=!stage;
   if(!stage){bar.value=0;return}
   const index=steps.findIndex(([key])=>key===stage);
   const text=steps[index]?.[1]||'Starting';
   bar.value=index+1;
   item.dataset.ready=String(stage==='ready');
   label.textContent=text;
   bar.setAttribute('aria-valuetext',text+(detail?' · '+detail:''));
  };
 }
 const camera=make('Camera',[['runtime','Software'],['backend','Graphics'],['participant_models','Models'],
  ['camera','Permission'],['video','Preview'],['inference','First frame'],['ready','Ready']]);
 const tracker=make('MediaPipe',[['runtime','Runtime'],['wasm','WebAssembly'],['model','Pose model'],['ready','Loaded']]);
 return s=>{
  const busy=s.starting||s.busy;
  meters.hidden=!busy&&!s.active&&!s.enabled;
  camera(busy?s.cameraStage||'runtime':s.active?'ready':'');
  tracker(!s.enabled?'':s.waiting?s.poseStage:'ready',s.poseSource);
 };
}
function editorHTML(embedded){
 return `<section class="studio">
 <header><strong><svg viewBox="0 0 28 28"><circle cx="14" cy="5" r="2.7"/><path d="M3 10l11 2 11-2M14 12v6l-6 8m6-8 6 8"/></svg> Pose Studio</strong>
 <div class="group"><button id="undo" title="Undo" aria-label="Undo">↶</button><button id="redo" title="Redo" aria-label="Redo">↷</button></div>
 <div class="spacer"></div><button id="import">Open</button><input hidden id="file" type="file" accept=".json,application/json">
 <button id="save">Save JSON</button><button id="export" class="accent">Export GLB</button>
 ${embedded?'<button id="close" aria-label="Return to DDD">Done</button>':''}</header>
 <div class="space"><section id="work" aria-label="Pose viewport">
 <div class="bar top"><select id="view" aria-label="Viewing angle">${Object.keys(views).map(x=>'<option>'+x+'</option>').join('')}<option disabled>Orbit</option></select>
 <button id="orbit" aria-pressed="false">360°</button><button id="home" title="Reset view" aria-label="Reset view">⌖</button>
 <button id="xray" aria-pressed="false">X-ray</button><button id="joints" aria-pressed="true">Joints</button></div>
 <div class="bar low"><button id="camera">${eyeIcon} <span></span></button><button id="selfie" hidden title="Preview without recognition">Mirror</button><button id="pipe" role="switch" aria-checked="false"></button><button hidden id="mask">Outline</button></div>
 <div id="feedback"><p id="status" role="status"></p></div></section>
 <aside>
 <div class="group modes"><button data-clip="Idle">Idle</button><button data-clip="Walk">Walk</button><button data-clip="Run">Run</button></div>
 <h3>Pose</h3>
 <div class="line"><select id="joint" aria-label="Selected joint"></select><button id="neutral">Reset pose</button></div>
 <div class="group axes"><button id="minus" aria-label="Rotate minus five degrees">−5°</button><select id="axis" aria-label="Rotation axis"><option>X axis</option><option>Y axis</option><option selected>Z axis</option></select><button id="plus" aria-label="Rotate plus five degrees">+5°</button></div>
 <div class="line"><input id="name" maxlength="32" placeholder="Pose name" aria-label="Pose name"><label><input id="duration" min="0.1" max="10" step="0.1" value="0.7" type="number" aria-label="Seconds to next pose"> sec</label></div>
 <div class="line"><button id="add" class="accent">+ Save pose</button><button id="replace">Update</button></div>
 <div class="pose-storage">
 <output id="storage" role="status"></output>
 <button id="retryDraft" hidden>Retry local save</button>
 <button id="pending" disabled title="Record your choice locally. No data will be sent.">Hold for HomeServer</button>
 </div>
 <p id="hint">Drag a dot to pose. Drag empty space to orbit. Scroll or pinch to zoom.</p>
 <button id="verify">Check MediaPipe</button>
 <button id="gnm" disabled title="Local copy of the saved 53-joint avatar motion for GNM Body 4.0. No likeness, face capture or sound.">Save GNM motion copy</button>
 <button id="fingers" hidden aria-pressed="false" title="Optional local hand landmarks, without Pinch actions">Fingers Off</button>
 <dialog id="health" style="max-width:min(90%,32rem);background:#102334;color:white;border:1px solid #40617b;border-radius:12px;overflow-wrap:anywhere">
 <strong>MediaPipe diagnostics</strong><p id="result" style="white-space:pre-line"></p>
 <button id="retryCheck">Recheck files</button> <button id="dismiss">Close</button></dialog>
 </aside></div>
 <footer><div class="line transport"><button id="play" class="accent" aria-label="Play">${playIcon}</button>
 <select id="motion" aria-label="Selected animation"><option>Idle</option><option>Walk</option><option>Run</option><option>Custom</option></select>
 <input type="range" min="0" max="10000" value="0" id="seek" aria-label="Animation timeline"><output id="time">0.00 s</output>
 <select id="rate" aria-label="Speed"><option value=".25">¼×</option><option value=".5">½×</option><option value="1" selected>1×</option><option value="1.5">1.5×</option><option value="2">2×</option></select></div>
 <div class="line seq"><b>Keyframes <span id="count"></span></b>
 <button id="prev" aria-label="Move pose earlier">←</button><button id="next" aria-label="Move pose later">→</button>
 <button id="ease">Smooth</button><button id="remove">Delete</button></div>
 <div id="keys" role="list" aria-label="Saved poses"></div></footer>
 </section>`;
}
export function studio(config){
 const {raw,style,embedded,owner,agent,conversation,scope,live,eyes,base}=config;
 const {signal}=scope,rig=humanRig(raw);
 const elem=(tag,cls='')=>{const el=document.createElement(tag);el.className=cls;return el};
 const listen=(el,event,fn,options={})=>el.addEventListener(event,fn,{...options,signal});
 const panel=elem(embedded?'dialog':'div','ddd-studio');
 panel.setAttribute('aria-label','Pose Studio');
 const host=elem('div','studio-host');panel.append(host);
 const root=host.attachShadow({mode:'open'});
 root.innerHTML='<style>'+style+'</style>'+editorHTML(embedded);
 const $=id=>root.getElementById(id),work=$('work');
 const wrap=elem('div','pose-stage'),stage=elem('canvas','pose-surface'),overlay=elem('canvas','pose-dots');
 wrap.append(stage,overlay);overlay.setAttribute('aria-label','Drag joints or orbit the model');
 const renderer=rig.renderer(stage),canvas=renderer.canvas,ctx=overlay.getContext('2d');
 let opened=!embedded,dirty=true,last=0,raf=0,visible=true,animating=!embedded&&!window.matchMedia('(prefers-reduced-motion: reduce)').matches;
 let clip='Idle',playing=false,phase=0,rate=1,pose=rig.sample('Idle',0),edits=false;
 let rotation=false,handles=true,selected=9,index=-1,keys=[],undo=[],redo=[],camPose=null,outline=null,wantMask=true;
 let scale=1,px=1,points=[],view={yaw:0,elev:0,zoom:1,panX:0,panY:0,xray:false};
 let previousDraw=0,previousStatus='',tipUntil=0,suspended=false;
 const storage=poseDraftStore(config,rig.rest);
 const dock=embedded?config.dock:work;
 const insert=node=>node.insertBefore(wrap,node.firstChild);
 insert(dock);
 const hostPanel=embedded?config.panel:document.body;
 hostPanel.append(panel);
 const say=(txt,ms=3200)=>{tipUntil=performance.now()+ms;$('status').textContent=txt};
 const storageMessages={
  empty:'New loop · Not saved',
  legacy:'Original local poses · Edits use a separate draft.',
  draft:'Local draft · This browser only',
  pending:'Pending · Local draft only. HomeServer delivery is unavailable.',
  edit:'Unsaved edit · Add or update a pose to keep it.',
  saving:'Saving a local draft…',
  locked:'Storage unavailable or profile changed. Existing files are untouched.',
  error:'Not saved · Kept in this tab. Retry or use Save JSON.',
  conflict:'A different draft exists. This edit stays in this tab. Use Save JSON.'
 };
 keys=storage.keys;
 let state=storage.state,edited=false,unsaved=false,request=0,hold=state==='pending';
 function report(){
  const visible=edited&&!unsaved&&!['locked','conflict'].includes(state)?'edit':state;
  $('storage').dataset.state=visible;
  $('storage').textContent=visible==='locked'&&storage.valid()?
   'Local storage unavailable. Use Save JSON to keep your poses.':storageMessages[visible];
  $('retryDraft').hidden=state!=='error'||edited;
  $('pending').hidden=hold&&state==='pending';
  $('pending').disabled=edited||!keys.length||!['draft','legacy'].includes(state);
 }
 function markEdit(){edited=true;report()}
 function allowReplace(){
  if(!edited)return true;
  if(!confirm('Discard this unsaved pose edit? Add or update a pose first to keep it.'))return false;
  edited=false;report();return true;
 }
 function persist(pending=false){
  hold=pending;edited=false;unsaved=true;
  const version=++request,json=pack(keys);
  state='saving';report();
  storage.write(json,pending).then(result=>{
   if(version!==request||signal.aborted)return;
   state=result;
   unsaved=!['draft','pending'].includes(state);
   report();
  });
 }
 const prior=storage.valid()?recoverInTab(storage):null;
 if(prior){
  ({keys,pose,index,phase,clip,edits}=prior.snapshot);
  edited=prior.edited;unsaved=prior.unsaved;hold=prior.hold;
  if(prior.baseline!==storage.baseline()||prior.legacy!==storage.legacy)state='conflict';
  else if(unsaved)state='error';
 }
 listen(window,'storage',event=>{
  if(!storage.watch(event.key))return;
  try{if(!storage.changed())return}catch{}
  state='conflict';report();
 });
 listen(window,'beforeunload',event=>{
  if(edited||unsaved)warnDraftLoss(event)
 });
 for(const id of ['name','duration'])listen($(id),'input',markEdit);
 listen($('retryDraft'),'click',()=>persist(hold));
 listen($('pending'),'click',()=>persist(true));
 report();
 const idle=()=>rig.sample('Idle',0);
 function snapshot(){
  return {keys:keys.slice(),pose:pose.slice(),index,phase,clip,edits};
 }
 function remember(){undo.push(snapshot());if(undo.length>48)undo.shift();redo=[];sync()}
 function restore(from,to){
  if(!from.length)return;
  body.off();to.push(snapshot());const rec=from.pop();
  ({keys,pose,index,phase,clip,edits}=rec);playing=false;persist();list();sync();dirty=true;
 }
 const duration=()=>clip==='Custom'?keys.reduce((a,k)=>a+k.ms,0)/1000:rig.clips[clip].duration;
 const sample=()=>clip==='Custom'?(keys.length?sequence(keys,phase):idle()):rig.sample(clip,phase);
 function showPhase(){
  $('seek').value=Math.round(phase*10000);$('time').textContent=(phase*duration()).toFixed(2)+' s';
 }
 function choose(newClip,play=true){
  if(newClip==='Custom'&&!keys.length||!allowReplace()){sync();return}
  body.off();phase=0;clip=newClip;edits=false;playing=play;pose=sample();index=-1;selectedFields();
  if(embedded)config.changeClip(clip,keys.length);
  dirty=true;sync();
 }
 function selectedFields(){
  const k=keys[index];
  $('name').value=k?.name||'';$('duration').value=(k?.ms||700)/1000;
 }
 function select(i){
  const k=keys[i];if(!k)return;
  body.off();index=i;clip='Custom';playing=false;edits=false;
  phase=keys.slice(0,i).reduce((a,x)=>a+x.ms,0)/(duration()*1000);
  pose=k.pose.slice();selectedFields();dirty=true;sync();
 }
 function list(){
  const track=$('keys');track.replaceChildren();
  if(!keys.length)track.textContent='Save two or more poses to build a loop.';
  keys.forEach((k,i)=>{
   const b=elem('button');b.type='button';b.dataset.key=i;b.setAttribute('role','listitem');
   const n=elem('b');n.textContent=(i+1).toString().padStart(2,'0');
   const t=elem('span');t.textContent=k.name;
   const time=elem('small');time.textContent=(k.ms/1000).toFixed(2)+' s';
   b.append(n,t,time);track.append(b);
  });
  if(embedded)config.changeClip(clip,keys.length);
  selectedFields();sync();
 }
 function storePose(replace){
  if(replace&&index<0)return;
  if(!replace&&keys.length>=120){say('This loop holds 120 poses. Export it or remove one.');return}
  const captured=(camPose||pose).slice();
  remember();
  const i=replace?index:keys.length;
  const given=$('name').value.trim();
  const key={pose:captured,name:(!replace&&given===keys[index]?.name?'':given)||'Pose '+(i+1),
   ms:Math.round(clamp(Number($('duration').value)||.7,.1,10)*1000),smooth:replace?keys[index].smooth:true};
  keys[i]=key;
  const tracking=body.status().enabled;
  index=i;list();persist();
  if(!tracking)select(i);
  $('keys').scrollLeft=replace?$('keys').scrollLeft:$('keys').scrollWidth;
 }
 function change(action){
  if(index<0||!allowReplace())return;
  remember();
  if(action==='remove'){keys.splice(index,1);index=Math.min(index,keys.length-1)}
  else if(action==='ease')keys[index]={...keys[index],smooth:!keys[index].smooth};
  else{const j=clamp(index+(action==='prev'?-1:1),0,keys.length-1);[keys[j],keys[index]]=[keys[index],keys[j]];index=j}
  if(!keys.length){clip='Idle';pose=idle();phase=0;playing=false;dirty=true}
  persist();list();select(index);
 }
 function sync(){
  $('play').innerHTML=playing?pauseIcon:playIcon;
  $('play').setAttribute('aria-label',playing?'Pause':'Play');
  $('motion').value=clip;$('motion').options[3].disabled=!keys.length;
  $('view').value=Object.keys(views).find(k=>Math.abs(view.yaw-views[k][0]*rad)<.00001&&Math.abs(view.elev-views[k][1]*rad)<.00001)||'Orbit';
  $('joints').setAttribute('aria-pressed',String(handles));$('orbit').setAttribute('aria-pressed',String(rotation));
  $('xray').setAttribute('aria-pressed',String(view.xray));$('joint').value=selected;
  $('count').textContent=keys.length;$('undo').disabled=!undo.length;$('redo').disabled=!redo.length;
  $('prev').disabled=index<=0;$('next').disabled=index<0||index>=keys.length-1;
  for(const n of ['replace','remove','ease'])$(n).disabled=index<0;
  $('ease').textContent=keys[index]?.smooth===false?'Linear':'Smooth';
  $('gnm').disabled=$('save').disabled=$('export').disabled=!keys.length;
  for(const b of root.querySelectorAll('[data-key]'))b.setAttribute('aria-pressed',String(Number(b.dataset.key)===index));
  for(const b of root.querySelectorAll('[data-clip]'))b.setAttribute('aria-pressed',String(b.dataset.clip===clip&&!edits));
  showPhase();dirty=true;
 }
 function edit(){
  const p=(camPose||pose).slice();
  if(body.status().enabled)body.off();
  pose=p;playing=false;edits=true;handles=true;sync();
 }
 function angular(dir){
  remember();edit();const axis=[0,0,0];axis[$('axis').selectedIndex]=1;
  pose=rig.turn(pose,selected,axis,dir*5*rad);dirty=true;markEdit();
 }
 function cameraView(name){
  if(name==='360°'){rotation=true;view.elev=0;sync();return}
  const v=views[name];if(!v)return;
  view.yaw=v[0]*rad;view.elev=v[1]*rad;view.zoom=1;view.panX=view.panY=0;rotation=false;
  if(embedded)config.changeView(name);
  sync();
 }
 function play(){
  if(!allowReplace())return;
  body.off();if(edits&&keys.length){clip='Custom';phase=0}
  edits=false;playing=!playing;
  if(playing){pose=sample();index=-1;selectedFields()}
  sync();
 }
 function diagnostics(s){
  const source={local:'Cloud',pinch:'Pinch',public:'Public download'}[s.poseSource];
  const state=s.starting||s.busy?'starting':s.active?'active':'off';
  return ['Camera · '+state,s.message,
   'Tracker · '+s.poseStage+(source?' · '+source:''),
   s.poseFailure?'Load issue · '+s.poseFailure:'',
   s.pinchHealth?'Pinch · '+s.pinchHealth:'',
   ...s.pinchIssues,'Cloud · '+s.health,...s.issues,
   camPose?'Mapped joints · '+mappedCount+' of 12 anchors':'',
   camPose?'Outline · '+(!outline?'no mask':!outline.fit?'fit unavailable':!wantMask?'off':
    view.yaw||view.elev?'return to Front':'fitted to front view'):'',
   s.poseFailure||s.issues.length?'Check file paths and MIME types. Toggle MediaPipe off and on to retry.':''
  ].filter(Boolean).join('\n');
 }
 const showMeters=startupMeters($('feedback'));
 let mappedCount=0;
 let roomListener=null;
 function showStatus(){
  const s=body.status();
  showMeters(s);
  $('retryCheck').disabled=s.checking;
  $('result').textContent=diagnostics(s);
  const text=s.starting||s.busy?'Cancel start':s.active?'Stop camera':embedded?'Start Agent Eyes camera':'Start camera';
  $('camera').querySelector('span').textContent=text;
  $('selfie').hidden=s.active||s.starting||s.busy||!eyes()?.openMirror;
  $('pipe').textContent=s.waiting?'Cancel load':'MediaPipe '+(s.enabled?'On':'Off');
  $('pipe').setAttribute('aria-checked',String(s.enabled));
  $('fingers').hidden=!s.enabled||!s.poseOnly||s.waiting;
  $('fingers').textContent=s.handMode==='Cancel'?'Cancel hand load':'Fingers '+s.handMode;
  $('fingers').setAttribute('aria-pressed',String(s.handMode==='On'));
  $('mask').hidden=!s.enabled;$('mask').setAttribute('aria-pressed',String(wantMask));
  if(previousStatus!==s.message){tipUntil=0;previousStatus=s.message}
  if(performance.now()>=tipUntil)$('status').textContent=s.message;
  if(embedded)config.status(s,text);
  roomListener?.status(s);
  dirty=true;
 }
 let poseAt=0;
 const body=bodyController({eyes,maskVisible:()=>wantMask&&!roomListener,paintFrame:config.paintFrame,allowed:()=>!suspended&&live()&&(opened||!config.paused()),owner,agent,conversation,local:base,rig,signal,onChange:showStatus,
  onPose(data,mask,aspect){
   if(!data){camPose=outline=null;dirty=true;roomListener?.frame(null);return null}
   // A fixed blend adds visible lag to slow webcam feeds. Use elapsed
   // time so a stale shoulder pose cannot pull a fresh pose backwards.
   const now=performance.now(),blend=Math.min(1,1-Math.exp(-Math.max(1,now-poseAt)/94));
   camPose=camPose?mixPose(camPose,data.pose,blend):data.pose;
   poseAt=now;
   outline=mask?{mask,aspect,fit:rig.fit(camPose,data.pairs)}:null;
   // A single in-memory subscriber shares the existing solve. No mask, RGB or video leaves the tracker.
   roomListener?.frame({pose:camPose,pairs:data.pairs,upper:data.upper,soles:data.soles,aspect});
   mappedCount=data.pairs.length;
   dirty=true;return camPose;
  }});
 async function selfie(event){
  const current=()=>!signal.aborted&&!suspended&&live()&&(opened||!config.paused());
  if(!current()||$('selfie').hidden)return;
  const started=await eyes()?.openMirror?.(event,{signal,live:current,enablePose:()=>{if(current())pipe()}});
  if(!started&&current())say('Camera unavailable. Check permissions and the active Chat.');
  return started;
 }
 function pipe(){
  if(!body.status().enabled){
   if(body.status().active){playing=false;cameraView('Front');view.xray=false;wantMask=true}
  }
  void body.toggle();sync();
 }
 function project(v){
  const x=v[0],y=v[1]-.885,z=v[2]-.017,c=Math.cos(view.yaw),s=Math.sin(view.yaw);
  return [canvas.width*(.5+view.panX)+scale*(c*x+s*z),
    canvas.height*(.5+view.panY)-scale*(Math.cos(view.elev)*y-Math.sin(view.elev)*(c*z-s*x))];
 }
 function unproject(dx,dy,depth){
  const a=Math.cos(view.yaw),b=Math.sin(view.yaw),c=Math.cos(view.elev),s=Math.sin(view.elev);
  return [(a*dx+b*s*dy-b*c*depth)/scale,(-c*dy+s*depth)/scale,(b*dx-a*s*dy+a*c*depth)/scale];
 }
 function render(){
  const p=camPose||pose;
  scale=view.zoom*Math.min(canvas.height/(opened?2.08:1.93),canvas.width/(opened?1.48:1.27));
  const stroke=px*Math.max(opened?.82:.61,Math.min(1.5,canvas.height/px/1040))*Math.pow(view.zoom,.22);
  renderer.paint(p,view,scale,stroke);
  ctx.clearRect(0,0,canvas.width,canvas.height);
  const front=Math.abs(view.yaw)<.00001&&Math.abs(view.elev)<.00001;
  if($('health').open){
   const info=diagnostics(body.status());
   if($('result').textContent!==info)$('result').textContent=info;
  }
  const masked=!!(front&&outline?.fit&&wantMask);
  canvas.style.opacity=masked?'0':'1';
  if(masked){
   const {fit,mask,aspect}=outline;
   const [x,y]=project([...fit.xy,.017]),h=fit.scale*scale,w=h*aspect;
   ctx.drawImage(canvas,0,0);
   ctx.globalCompositeOperation='destination-in';ctx.drawImage(mask,x,y,w,h);
   ctx.globalCompositeOperation='destination-over';ctx.globalAlpha=.43;ctx.drawImage(mask,x,y,w,h);
   ctx.globalAlpha=1;ctx.globalCompositeOperation='source-over';
  }
  points=rig.points(p).map(project);
  if(opened&&handles&&!playing&&!camPose){
   points.forEach(([x,y],i)=>{
    ctx.beginPath();ctx.arc(x,y,px*(i===selected?6.3:4.3),0,Math.PI*2);
    ctx.fillStyle=i===selected?'#ffab4a':'#95fff1';ctx.fill();
    ctx.lineWidth=px*1.6;ctx.strokeStyle='#04233a';ctx.stroke();
   });
  }
  if(!opened){
   // The DDD lead endpoints are the projected live joints, including on orbit.
   config.onDraw([0,5,14,9,2,6,13].map(i=>[points[i][0]/canvas.width,points[i][1]/canvas.height]));
  }
  dirty=false;
 }
 function resize(){
  const w=wrap.clientWidth,h=wrap.clientHeight;
  if(!w||!h)return;
  px=Math.min(renderer.cpu?1.4:2.5,Math.max(opened?1.6:2,window.devicePixelRatio||1),Math.sqrt((renderer.cpu?950000:3800000)/(w*h)));
  canvas.width=overlay.width=Math.max(1,Math.round(w*px));canvas.height=overlay.height=Math.max(1,Math.round(h*px));
  dirty=true;
 }
 const watch=new ResizeObserver(resize);watch.observe(wrap);
 const intersection=new IntersectionObserver(e=>{visible=e.at(-1).isIntersecting;dirty=true});intersection.observe(wrap);

 function tick(now){
  if(signal.aborted)return;
  raf=requestAnimationFrame(tick);
  const delta=last?Math.min(.12,(now-last)/1000):0;last=now;
  if(tipUntil&&now>=tipUntil){tipUntil=0;showStatus()}
  const enabled=!document.hidden&&live()&&(opened||config.enabled());
  if(body.tracking()&&(!live()||document.hidden||suspended||(!opened&&config.paused())))body.off();
  // A full-screen room owns drawing while subscribed. Keep acquisition running.
  if(!visible||!live()||document.hidden||suspended||roomListener||config.pairActive?.())return;
  const moving=enabled&&(opened?playing:animating)&&!body.tracking();
  if(moving&&duration()>0){phase=(phase+delta*rate/duration())%1;pose=sample();dirty=true}
  if(rotation&&enabled){view.yaw+=delta*.56;dirty=true}
  const minFrame=camPose?(matchMedia('(pointer: coarse)').matches?47:30):renderer.cpu?60:32;
  if(dirty&&now-previousDraw>=(opened?0:minFrame)){
   previousDraw=now;render();if(camPose)body.painted(renderer.cpu);if(opened)showPhase();
  }
 }
 let drag=null,contacts=new Map();
 const ray=(e)=>{const r=overlay.getBoundingClientRect();return [(e.clientX-r.left)*canvas.width/r.width,(e.clientY-r.top)*canvas.height/r.height]};
 const distance=()=>{const [a,b]=Array.from(contacts.values());return Math.hypot(a[0]-b[0],a[1]-b[1])};
 function zoom(factor){
  if(!opened)return;
  view.zoom=clamp(view.zoom*factor,.5,5);if(view.zoom<=1)view.panX=view.panY=0;dirty=true;
 }
 listen(overlay,'pointerdown',e=>{
  if(suspended)return;
  const p=ray(e);
  contacts.set(e.pointerId,p);overlay.setPointerCapture(e.pointerId);
  if(contacts.size>1){drag=null;return}
  rotation=false;
  let best=(e.pointerType==='touch'?20:12)*px,hit=-1;
  if(opened&&handles&&!playing&&!camPose&&!e.shiftKey){
   points.forEach(([x,y],i)=>{const d=Math.hypot(x-p[0],y-p[1]);if(d<best){best=d;hit=i}});
  }
  drag={p,hit,pose:pose.slice(),yaw:view.yaw,elev:view.elev,x:view.panX,y:view.panY,pan:e.shiftKey||e.button===2,depth:e.altKey};
  if(hit>=0){selected=hit;sync()}
 });
 listen(overlay,'pointermove',e=>{
  const old=contacts.get(e.pointerId);if(!old)return;
  const d=contacts.size===2?distance():0,p=ray(e);contacts.set(e.pointerId,p);
  if(d>0){zoom(distance()/d);if(opened){view.panX+=(p[0]-old[0])/(2*canvas.width);view.panY+=(p[1]-old[1])/(2*canvas.height)}return}
  if(!drag)return;
  const x=p[0]-drag.p[0],y=p[1]-drag.p[1];
  if(!drag.moved&&Math.hypot(x,y)<2*px)return;
  if(drag.hit>=0){
   if(!drag.moved){remember();edit();markEdit()}
   pose=rig.drag(drag.pose,drag.hit,unproject(x,drag.depth?0:y,drag.depth?-y:0));
  }else if(opened&&drag.pan){
   view.panX=drag.x+x/canvas.width;view.panY=drag.y+y/canvas.height;
  }else{
   view.yaw=drag.yaw+x/px*.011;view.elev=clamp(drag.elev+y/px*.009,-Math.PI/2,Math.PI/2);
   $('view').value='Orbit';$('orbit').setAttribute('aria-pressed','false');
   if(embedded)config.changeView('Orbit');
  }
  drag.moved=true;dirty=true;
 });
 function up(e){contacts.delete(e.pointerId);drag=null}
 for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(overlay,event,up);
 listen(overlay,'wheel',e=>{if(opened){e.preventDefault();zoom(Math.exp(-e.deltaY*.0017))}},{passive:false});
 listen(overlay,'contextmenu',e=>e.preventDefault());
 listen(overlay,'dblclick',()=>cameraView('Front'));
 function open(){
  if(opened)return;
  opened=true;playing=false;handles=true;rotation=false;
  panel.showModal();insert(work);resize();showStatus();sync();
 }
 function close(){
  if(!embedded||!opened)return;
  if($('health').open)$('health').close();
  opened=false;if(panel.open)panel.close();
  if(clip==='Custom'&&!keys.length)clip='Idle';
  animating=!edits&&(clip!=='Custom'||keys.length>1);
  rotation=false;view.panX=view.panY=0;view.zoom=1;view.xray=false;
  insert(dock);resize();config.changeClip(clip,keys.length);sync();config.changeView($('view').value);showStatus();
  config.focus();
 }
 if(embedded){
  listen($('close'),'click',close);
  listen(panel,'cancel',e=>{e.preventDefault();close()});
  listen(panel,'close',close);
 }
 listen(panel,'keydown',e=>{
  e.stopPropagation();const target=e.composedPath()[0];
  if(['INPUT','SELECT'].includes(target.tagName))return;
  if(e.key===' '&&target.tagName!=='BUTTON'){e.preventDefault();play()}
  if((e.metaKey||e.ctrlKey)&&e.key.toLowerCase()==='z'){e.preventDefault();e.shiftKey?restore(redo,undo):restore(undo,redo)}
 });
 rig.handles.forEach(([joint],i)=>$('joint').add(new Option(label(joint),i)));
 listen($('joint'),'change',()=>{selected=+$('joint').value;edit()});
 listen($('view'),'change',()=>cameraView($('view').value));
 listen($('motion'),'change',()=>choose($('motion').value));
 listen($('rate'),'change',()=>{rate=+$('rate').value});
 listen($('seek'),'input',()=>{if(!allowReplace()){showPhase();return}body.off();playing=edits=false;phase=Number($('seek').value)/10000;pose=sample();index=-1;selectedFields();sync()});
 listen($('keys'),'click',e=>{const b=e.target.closest('[data-key]');if(b&&allowReplace())select(+b.dataset.key)});
 for(const b of root.querySelectorAll('[data-clip]'))listen(b,'click',()=>choose(b.dataset.clip));
 for(const key of ['prev','next','remove','ease'])listen($(key),'click',()=>change(key));
 const actions={fingers:()=>void body.toggleHands(),verify:()=>{showStatus();$('health').showModal();void body.verify()},
  dismiss:()=>$('health').close(),retryCheck:()=>void body.verify(),play,orbit:()=>{rotation=!rotation;sync()},home:()=>cameraView('Front'),
  joints:()=>{if(playing||body.status().enabled)edit();else{handles=!handles;sync()}},
  xray:()=>{view.xray=!view.xray;sync()},plus:()=>angular(1),minus:()=>angular(-1),
  neutral:()=>{remember();edit();pose=rig.rest.slice();dirty=true;markEdit()},
  undo:()=>restore(undo,redo),redo:()=>restore(redo,undo),
  add:()=>storePose(false),replace:()=>storePose(true),
  save:()=>storage.valid()&&download(new Blob([pack(keys)],{type:'application/json'}),'VP3-poses.json'),
  export:()=>storage.valid()&&download(rig.exportAnimation(keys),'VP3-animation.glb'),
  gnm:async()=>{
   if(!keys.length||!storage.valid()||!live()||document.hidden)return;
   const original=pack(keys);
   try{
    const {motionCopy}=await import('./ddd-gnm-r7.js?v=1');
    if(!storage.valid()||!live()||document.hidden||!opened||original!==pack(keys))return;
    const copy=motionCopy(rig,unpack(original,rig.rest));
    download(new Blob([JSON.stringify(copy)],{type:'application/json'}),'VP3-GNM-motion.json');
    say('Local Body motion copy. Face and eyes stay neutral. No audio or likeness included.');
   }catch{say('Could not export this motion. Your saved poses are unchanged.')}
  },
  import:()=>$('file').click(),camera:()=>void body.toggleCamera(),selfie,pipe,
  mask:()=>{wantMask=!wantMask;if(wantMask)cameraView('Front');showStatus()}};
 for(const [id,fn] of Object.entries(actions))listen($(id),'click',fn);
 listen($('file'),'change',async()=>{
  const file=$('file').files[0];$('file').value='';if(!file)return;
  try{
   if(file.size>1600000)throw Error();
   const arr=unpack(await file.text(),rig.rest);
   if(!storage.valid())return;
   if(!arr.length||keys.length+arr.length>120)throw Error();
   if(!allowReplace())return;
   remember();const start=keys.length;keys=keys.concat(arr);list();select(start);persist();
  }catch{say('Choose a VP3 pose file. Each loop holds up to 120 poses.')}
 });
 signal.addEventListener('abort',()=>{
  cancelAnimationFrame(raf);watch.disconnect();intersection.disconnect();
  if(panel.open)panel.close();panel.remove();wrap.remove();renderer.free();
  if((unsaved||edited)&&storage.account){
   keepInTab(storage,{snapshot:snapshot(),name:$('name').value,duration:$('duration').value,
    edited,unsaved,hold,baseline:storage.baseline(),legacy:storage.legacy});
  }
  camPose=outline=null;undo=[];redo=[];keys=[];
 },{once:true});
 if(embedded){animating=true;view.yaw=rad*15;view.elev=rad*4}
 selected=7;list();
 if(prior?.edited){$('name').value=prior.name;$('duration').value=prior.duration;animating=false}
 resize();showStatus();render();raf=requestAnimationFrame(tick);
 const roomMotion={
  rig,
  connect(consumer,life){
   if(life.aborted||signal.aborted||roomListener||!live())throw Error('Return to your active DDD camera.');
   const owned=!body.tracking();
   roomListener=consumer;
   life.addEventListener('abort',()=>{
    if(roomListener!==consumer)return;
    roomListener=null;dirty=true;
    if(owned&&body.tracking())body.off();
   },{once:true});
   if(owned)void body.toggle(true);
   else consumer.status(body.status());
   return owned
  }
 };
 return {open,close,selfie,pipe,roomMotion,camera:()=>void body.toggleCamera(),mask:actions.mask,view:cameraView,metrics:body.metrics,
  choose:name=>{choose(name,false);animating=true},
  suspend:value=>{suspended=value;if(value){body.release();if(opened)close()}dirty=true},
  haltTracking:()=>body.off()};
}
