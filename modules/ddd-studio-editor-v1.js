// No ambient storage, ROOM bus, fetch or owner grant. Only the local, pinned
// HomeServer display passes a scoped request function at construction time.
import {prepareStudio01} from './ddd-studio-package-v1.js';
import {checkPlacement,poseLayout,checkWalk,checkMove} from './ddd-studio-motion-v1.js';
import {start,step,zero,blank,applySteps,ambiguous,valueOf,supportLock,inventorySteps,surfaceAction} from './ddd-studio-edits-v1.js';
import {exportStudioRoom,inspectStudioRoom,MAX_STUDIO_ROOM_BYTES} from './ddd-studio-roomfile-v1.js';

const hit=(action,label,extra='')=>`<button type="button" data-do="${action}" ${extra}>${label}</button>`;
const privateText='autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"';
const cm=n=>n/10000;
const metres=n=>(n/1e6).toFixed(3);
const poseName=p=>`X ${cm(p.x)} cm · Z ${cm(p.z)} cm · ${p.yaw}°`;
const date=ms=>new Date(ms).toLocaleString(undefined,{month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'});
const format=v=>{
 if(v===null)return 'Removed';
 if(typeof v==='boolean')return v?'Yes':'No';
 if(typeof v!=='object')return v||'—';
 return v.label?`${v.label} · X ${cm(v.x)} cm · Z ${cm(v.z)} cm · ${cm(v.w)} × ${cm(v.d)} cm`:poseName(v);
};
const same=(a,b)=>a.x===b.x&&a.z===b.z&&a.yaw===b.yaw;
const fields={pose:'Position',label:'Name',note:'Note',lock:'Position lock',support:'Support',zone:'Zone'};
const buttons=[
 ['arrange','Arrange'],['details','Details'],['zones','Zones'],['files','Files']
];
const tabs=buttons.map(([key,name])=>hit(key,name,'data-tab')).join('');
const markup=`
 <nav aria-label="Room editor">${tabs}</nav>
 <section class="selection">
  <select aria-label="Selected object"></select>
  <button type="button" data-do="visibility"></button>
 </section>
 <div class="inspector"></div>
 <div class="journal">
  <div class="report" role="status" aria-live="polite"></div>
  <div class="row history">${hit('undo','Undo') + hit('redo','Redo') + hit('commit','Save changes','class="primary"')}</div>
 </div>`;

export async function editRoom({root,base,file,signal,guard,show,ownerPort,close,moved}){
 const {r0}=await prepareStudio01(file);
 if(!guard())return;
 const $=s=>root.querySelector(s),aside=$('aside');
 let saved=ownerPort?await ownerPort.request({verb:'read'}):{status:'preview',room:'sample',device:'Local preview'};
 if(!guard())return;
 if(!['ok','empty','preview'].includes(saved.status))throw Error('Local authorization unavailable');
 let tab='arrange',selected='desk',actor=[...start],route=false,increment=20,zoneId='zone1';
 let doc=saved.document||blank(),past=[],future=[],prompt=null,busy=false,uncertain=null,link=null,layout;
 const hidden=new Set(),view=$('.screen'),label=$('.simulated');
 aside.innerHTML=markup;aside.setAttribute('aria-label','Room editor');
 view.classList.add('editing');
 $('#editRoom').remove();
 label.textContent=ownerPort?'HomeServer':'Preview';
 const panel=$('.inspector'),selector=$('.selection select'),report=$('.report');
 const action=name=>aside.querySelector('[data-do="'+name+'"]');
 const say=(message,warn=false)=>{report.textContent=message;report.classList.toggle('warning',warn)};
 const origin=()=>saved.document||blank();
 const dirty=()=>past.length>0;
 let pending=null;
 const pendingMessage='Unapplied changes · Apply or discard these fields first.';
 const blocked=()=>busy||!!uncertain||!!prompt||!!pending;
 const name=id=>base.objects[id]?.name||'Zone';
 const current=(id,field)=>valueOf(doc,id,field);
 const stamps=(id,field)=>doc.marks[id+'.'+field];
 const add=(target,tag,content,cls='')=>{
  const e=document.createElement(tag);e.textContent=content;e.className=cls;target.append(e);return e;
 };
 function stateText(){
  if(uncertain)return 'Save unconfirmed · Keep this window open';
  if(saved.status==='preview')return 'Local preview · GLB keeps geometry only. Labels and notes stay here.';
  if(saved.status==='empty')return dirty()?'Create a separate private copy first, then save your changes.':'Ready to create a separate private copy.';
  const c=saved.coverage;
  const status=c.status==='saved_locally'?'Saved locally':c.status==='saved_protected'?'Protected save confirmed':
   c.status==='rehearsal_verified'?'Rehearsal verified':'Confirmation unavailable';
  return `R${saved.index} · ${dirty()?'Unsaved changes':status} · ${c.covered?'Backed up':'Backup pending'}${c.overdue?' · Overdue':''}`;
 }
 function walk(target){
  if(blocked()||!guard())return false;
  try{
   checkWalk(layout,actor,target);
   actor=target.slice();paint();say('Avatar moved · room unchanged');return true;
  }catch{say('The avatar needs a clear path. Try a shorter step.',true);return false}
 }
 function select(id){
  if(blocked()||!guard()||!Object.hasOwn(r0.objects,id))return;
  selected=id;
  if(tab==='files'||tab==='zones')tab='arrange';
  render();
 }
 function paint(){
  layout=poseLayout(r0,doc.poses);
  show.edit(layout,{selected,hidden:[...hidden],actor,route,onSelect:select,onWalk:walk});
  $('.meta b').textContent=dirty()?'Room draft':saved.head?'Saved layout':'Original sample';
 }
 function checked(fn){
  try{fn()}catch(e){say(e.message||'Change refused. Your room is unchanged.',true)}
 }
 function apply(batch){
  if(!batch.length)return;
  if(past.flat().length+batch.length>64)throw Error(ownerPort?'Save before adding more changes.':'Preview limit reached. Undo a change or reopen the editor with your exported geometry.');
  const next=applySteps(r0,doc,batch,actor,saved.device);
  pending?.();
  past.push(batch);future=[];doc=next;prompt=null;render();
 }
 function undo(){
  if(!past.length)return;
  const remaining=past.slice(0,-1),batch=past.at(-1);
  const next=applySteps(r0,origin(),remaining.flat(),start,saved.device);
  let poses=doc.poses;
  for(let i=batch.length-1;i>=0;i--){
   if(batch[i].field!=='pose')continue;
   const prev=applySteps(r0,origin(),[...remaining.flat(),...batch.slice(0,i)],start,saved.device).poses;
   checkMove(r0,poses,prev,actor);
   poses=prev;
  }
  checkPlacement(poseLayout(r0,next.poses),actor);
  future.push(past.pop());doc=next;render();
 }
 function redo(){
  if(!future.length)return;
  const batch=future.at(-1);
  const next=applySteps(r0,doc,batch,actor,saved.device);
  past.push(future.pop());doc=next;render();
 }
 function propose(steps,title){
  if(!steps.length){say('No changes found.');return}
  applySteps(r0,doc,steps,actor,saved.device);
  prompt={type:'proposal',steps,title};render();
 }
 function move(dx,dz,turn=0){
  const id=r0.objects[selected].parentId||selected,p=current(id,'pose');
  const target={x:p.x+dx*increment*10000,z:p.z+dz*increment*10000,yaw:(p.yaw+turn+360)%360};
  apply([step(id,'pose',target)]);
 }
 function revision(next){
  const value=next.document||blank();
  const room=poseLayout(r0,value.poses);
  checkPlacement(room);
  try{checkPlacement(room,actor)}catch{actor=[...start]}
  saved=next;doc=value;past=[];future=[];prompt=null;uncertain=null;
  render();
 }
 async function save(retry=false,conflict=null){
  if(!ownerPort||busy||!guard())return;
  let request=uncertain;
  if(!retry){
   const operation=crypto.randomUUID();
   request=saved.status==='empty'?{verb:'create',operation}:
    {verb:'save',operation,parent:conflict?.head||saved.head,
     journal:{steps:past.flat(),origin:saved.head,choices:conflict?.choices||[]}};
  }
  if(!request)return;
  busy=true;render();say('Waiting for the local HomeServer…');
  try{
   let answer;
   if(retry){
    answer=await ownerPort.request({verb:'receipt',operation:request.operation});
    if(!guard())return;
   }
   if(!answer||answer.status==='missing')answer=await ownerPort.request(request);
   if(!guard())return;
   if(answer.status==='conflict'){
    uncertain=null;
    if(!saved.head){prompt={type:'reload',title:'Another copy was saved first.'}}
    else prompt={type:'conflict',latest:answer.latest,choices:past.flat().map(()=>null)};
   }else if(answer.status==='ok'){
    if(request.verb==='create'&&dirty()){
     if(answer.index===0)saved=answer;
     else prompt={type:'reload',title:'Another device has already edited this copy.'};
     uncertain=null;
    }else revision(answer);
   }else if(answer.status==='refused'){
    uncertain=null;prompt=null;
    say('Save refused. Check locks, clearance and available history.',true);
    return;
   }else if(answer.status==='locked'){close();return}
   else uncertain=request;
  }catch{uncertain=request}
  finally{
   busy=false;
   if(guard()){
    if(uncertain)prompt=null;
    const warning=report.classList.contains('warning')&&report.textContent;
    render();
    if(warning)say(warning,true);
   }
  }
 }
 function coverage(){
  if(!saved.coverage)return;
  const c=saved.coverage;
  add(panel,'h3',`Revision R${saved.index}`);
  add(panel,'p',c.last_verified_at?
   `Last backup verified ${date(c.last_verified_at*1000)}. ${c.covered?'Includes this revision.':'This revision is still pending.'}${c.overdue?' Overdue.':''}`:
   'No verified backup yet. Keep an independent recovery copy.');
  add(panel,'p','One local copy does not establish zero data loss.');
 }
 async function download(){
  if(busy||!guard())return;
  busy=true;render();
  try{
   const bytes=await exportStudioRoom(file,layout);
   if(!guard())return;
   if(ownerPort&&(await ownerPort.request({verb:'export',head:saved.head||null})).status!=='ok'){
    say('Room export needs separate approval from the owner.',true);return;
   }
   if(!guard())return;
   const a=document.createElement('a'),url=URL.createObjectURL(new Blob([bytes],{type:'model/gltf-binary'}));
   a.href=url;a.download='Studio-01-room.glb';a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);
   say('Room file prepared · geometry only.');
  }catch{say('The room could not be exported.',true)}
  finally{
   busy=false;if(guard()){const text=report.textContent;render();say(text)}
  }
 }
 async function load(input){
  const item=input.files?.[0];
  if(!item||blocked()||!guard())return;
  busy=true;render();
  let batch;
  try{
   if(input.id==='labelsFile'){
    if(item.size>65536)throw Error();
    batch=inventorySteps(JSON.parse(await item.text()),r0,saved.room);
   }else{
    if(item.size>MAX_STUDIO_ROOM_BYTES)throw Error();
    const {poses}=await inspectStudioRoom(new Uint8Array(await item.arrayBuffer()),file);
    batch=[];
    for(const [id,obj] of Object.entries(r0.objects)){
     if(!obj.block)continue;
     const target=poses[id]||zero();
     if(!same(target,current(id,'pose')))batch.push(step(id,'pose',target,'import'));
    }
   }
  }catch{/* A rejected file never reaches the renderer. */}
  finally{busy=false}
  if(!guard())return;
  render();
  if(!batch)say('Unsupported or incomplete file. The room is unchanged.',true);
  else checked(()=>propose(batch,'Review imported changes'));
 }
 function inspect(){
  const item=layout.objects[selected],id=item.parentId||selected,lock=supportLock(doc,r0,id);
  const [x,y,z]=item.world.xyzUm;
  const readout=add(panel,'div','','readout');
  for(const [axis,v] of [['X',x],['Y',y],['Z',z]]){
   const box=add(readout,'div','');add(box,'small',axis);add(box,'b',metres(v)+' m');
  }
  if(layout.objects[id].block){
   const box=add(panel,'div','','controls');
   box.innerHTML=`<div class="row"><h3>${id==='desk'?'Desk group':'Move object'}</h3>
    <select aria-label="Move distance" id="step">${[1,5,10,20,50].map(v=>`<option value="${v}">${v} cm</option>`).join('')}</select></div>
    <div class="pad">${hit('ccw','↶ 90°','aria-label="Turn group left"')+hit('north','↑','aria-label="Move north"')+
     hit('cw','↷ 90°','aria-label="Turn group right"')+hit('west','←','aria-label="Move left"')+
     hit('south','↓','aria-label="Move south"')+hit('east','→','aria-label="Move right"')}</div>`;
   $('#step').value=String(increment);
   for(const b of box.querySelectorAll('button'))b.disabled=!!lock;
   add(panel,'p',lock?`${name(lock)} is locked. Unlock it in Details.`:id==='desk'?
    'Moves both monitors and four other attached items. The chair stays put.':'Turns around the object’s own center.');
   if(id==='desk'&&!lock)panel.insertAdjacentHTML('beforeend',hit('suggest','Review 20 cm suggestion','class="wide"'));
  }else add(panel,'p','Fixed room surface · You can label this item in Details.');
  panel.insertAdjacentHTML('beforeend',`<div class="row switches">${hit('aisle','Show route','aria-pressed="'+route+'"')+hit('center','Recenter avatar')}</div>`);
 }
 function details(){
  const target=layout.objects[selected],isChild=target.parentId==='desk';
  panel.innerHTML=`<label>Name<input id="objectLabel" maxlength="48" ${privateText}></label>
   <label>Private note<input id="objectNote" maxlength="1000" ${privateText}></label>
   <div class="row">${hit('set','Apply details','class="solid"')+hit('lock',current(selected,'lock')?'Unlock position':'Lock position')}</div>`;
  $('#objectLabel').value=current(selected,'label');$('#objectNote').value=current(selected,'note');
  if(!target.block&&!isChild)action('lock').hidden=true;
  if(isChild){
   add(panel,'p','Supported by the work desk. This attachment stays fixed when the desk moves.');
   panel.insertAdjacentHTML('beforeend',hit('support',current(selected,'support')?'Desk support confirmed':'Confirm desk support','class="wide"'));
   action('support').disabled=current(selected,'support');
  }
  add(panel,'small','FIELD HISTORY · DIGITAL ROOM','eyebrow');
  for(const key of ['label','pose','support','note','lock']){
   const stamp=stamps(selected,key);
   if(!stamp&&key!=='pose')continue;
   add(panel,'p',stamp?`${fields[key]} · ${stamp.source} · ${stamp.device} · ${date(stamp.at)}`:'Position · Studio 01 reference');
  }
  if(ownerPort?.canvas&&saved.head&&!dirty()){
   const cue=add(panel,'button','Open linked Canvas record');
   cue.hidden=true;
   const record=saved.head,item=selected;
   link=surfaceAction(ownerPort.canvas,saved.room,record,item,
    ()=>guard()&&record===saved.head&&item===selected&&!dirty(),signal,()=>cue.remove());
   if(link){cue.hidden=false;cue.onclick=()=>link?.open()}
  }
 }
 function zones(){
  panel.innerHTML=`<div class="row"><h3>Floor zones</h3><select id="zones" aria-label="Floor zone"></select></div>
   <label>Zone name<input id="zoneName" maxlength="48" ${privateText}></label>
   <div class="metrics">${['X center','Z center','Width','Depth'].map((l,i)=>`<label>${l} · cm<input type="number" step="1" id="measure${i}"></label>`).join('')}</div>
   <div class="row">${hit('setZone','Apply zone','class="solid"')+hit('removeZone','Remove')}</div>`;
  for(let n=1;n<=16;n++){
   const key='zone'+n;
   $('#zones').add(new Option(doc.zones[key]?.label||'Zone '+n,key));
  }
  $('#zones').value=zoneId;
  const zone=doc.zones[zoneId];
  $('#zoneName').value=zone?.label||'';
  [zone?.x??0,zone?.z??0,zone?.w??1000000,zone?.d??1000000].forEach((v,i)=>$('#measure'+i).value=cm(v));
  action('removeZone').disabled=!zone;
  const overlap=Object.keys(doc.zones).filter(id=>ambiguous(doc.zones,id));
  const message=overlap.length?'Unresolved overlap · '+overlap.map(id=>doc.zones[id].label).join(', ')+'. Adjust these zones to separate them.':
   'Floor labels only. Zones cannot change routes or trigger devices.';
  add(panel,'p',message,overlap.length?'warning':'');
 }
 function files(){
  if(!ownerPort)add(panel,'p','For private revision history, open this editor from the local HomeServer. Browser drafts disappear on close.');
  coverage();
  if(saved.head){
   panel.insertAdjacentHTML('beforeend',`<div class="row">${hit('reload','Reload saved')+hit('revert','Revert last save')}</div>`);
   action('revert').disabled=dirty()||!saved.inverse?.length;
  }
  add(panel,'h3','Room-only GLB');
  add(panel,'p','Includes geometry and materials. Excludes the avatar, private names, notes and zones.');
  panel.insertAdjacentHTML('beforeend',hit('export','Export room GLB','class="wide solid"')+
   `<label class="upload">Import room GLB<input type="file" id="roomFile" accept=".glb"></label>
    <label class="upload">Import inventory<input type="file" id="labelsFile" accept=".json"></label>`);
  add(panel,'p','Only reviewed Studio 01 geometry and room-scoped label inventories are supported.');
 }
 function review(){
  add(panel,'h3',prompt.title||'Resolve competing edits');
  if(prompt.type==='conflict'){
   add(panel,'p','The saved room changed. Choose each field before saving. The latest version stays available.');
   const steps=past.flat(),groups=new Map();
   steps.forEach((s,i)=>{
    const key=s.id+'.'+s.field;
    if(!groups.has(key))groups.set(key,[]);
    groups.get(key).push(i);
   });
   for(const indices of groups.values()){
    const i=indices.at(-1),s=steps[i];
    const remote=prompt.latest.document,v=valueOf(remote,s.id,s.field),stamp=remote.marks[s.id+'.'+s.field];
    const row=add(panel,'div','','choice');
    add(row,'b',(s.field==='zone'?s.id:name(s.id))+' · '+fields[s.field]);
    add(row,'p','Last approved · '+format(valueOf(origin(),s.id,s.field)));
    add(row,'p','Saved · '+format(v)+(stamp?' · '+stamp.device+' · '+date(stamp.at):''));
    add(row,'p','Mine · '+format(s.value)+' · '+s.source+' · '+date(s.at));
    const choice=add(row,'select','');choice.setAttribute('aria-label','Decision '+(i+1));
    for(const [key,title] of [['','Leave unresolved'],['mine','Keep mine'],['latest','Keep saved']])choice.add(new Option(title,key));
    choice.value=prompt.choices[i]||'';
    choice.onchange=()=>{
     for(const index of indices)prompt.choices[index]=choice.value;
     action('resolve').disabled=prompt.choices.some(v=>!v);
    };
   }
   panel.insertAdjacentHTML('beforeend',hit('resolve','Confirm decisions','class="solid wide"'));
   action('resolve').disabled=prompt.choices.some(v=>!v);
  }else if(prompt.type==='proposal'){
   for(const s of prompt.steps){
    const row=add(panel,'div','','choice');
    add(row,'b',name(s.id)+' · '+fields[s.field]);
    add(row,'p','Last approved · '+format(valueOf(origin(),s.id,s.field)));
    add(row,'p','My changes · '+format(current(s.id,s.field)));
    add(row,'p',(s.source==='suggestion'?'Simulated suggestion':'Imported')+' · '+format(s.value));
   }
   panel.insertAdjacentHTML('beforeend',hit('accept','Apply to draft','class="solid wide"'));
  }else panel.insertAdjacentHTML('beforeend',hit('confirm',prompt.type==='exit'?'Discard and close':prompt.type==='revert'?'Save as new revision':'Load saved version','class="solid wide"'));
  panel.insertAdjacentHTML('beforeend',hit('cancel','Cancel','class="wide"'));
 }
 // Keep the live fields, including incomplete numbers, through failed Apply
 // attempts. Never redraw them from the journal while the user is typing.
 function watchFields(){
  const inputs=Array.from(panel.querySelectorAll('input'),input=>[input,input.value]);
  const submit=action(tab==='details'?'set':'setZone');
  const other=action(tab==='details'?'lock':'removeZone'),hidden=other.hidden;
  const pause=[...aside.querySelectorAll('button:enabled,select:enabled')].filter(el=>el!==submit);
  submit.insertAdjacentHTML('afterend',hit('discardInput','Discard input','hidden'));
  const discard=action('discardInput');
  function release(){
   pending=null;
   for(const control of pause)control.disabled=false;
   other.hidden=hidden;discard.hidden=true;
   say(stateText());
  }
  panel.oninput=e=>{
   if(e.target.tagName!=='INPUT'||!guard())return;
   const changed=inputs.some(([el,value])=>el.value!==value||el.validity.badInput);
   if(!changed){pending?.();return}
   if(!pending){
    pending=release;
    for(const control of pause)control.disabled=true;
    other.hidden=true;discard.hidden=false;
   }
   say(pendingMessage,true);
  };
 }
 function render(){
  if(!guard()||pending)return;
  panel.oninput=null;
  link?.stop();link=null;
  paint();
  const focus=root.activeElement?.dataset.do;
  const disabled=blocked();
  for(const b of aside.querySelectorAll('[data-tab]')){
   b.setAttribute('aria-pressed',String(b.dataset.do===tab));b.disabled=disabled;
  }
  selector.replaceChildren();
  for(const id of Object.keys(base.objects)){
   const nick=current(id,'label');
   selector.add(new Option((nick?nick+' · ':'')+name(id),id));
  }
  selector.value=selected;
  $('.selection').hidden=!!prompt||tab==='files'||tab==='zones';
  action('visibility').textContent=hidden.has(selected)?'Show':'Hide';
  panel.replaceChildren();panel.inert=busy||!!uncertain;
  $('.selection').inert=disabled;
  if(prompt)review();
  else ({arrange:inspect,details,zones,files})[tab]();
  action('undo').disabled=disabled||!past.length;
  action('redo').disabled=disabled||!future.length;
  const commit=action('commit');
  commit.textContent=uncertain?'Check receipt':!ownerPort?'Save GLB':saved.head?'Save changes':'Create copy';
  commit.disabled=busy||!!prompt||(!uncertain&&!!saved.head&&!dirty());
  if(!disabled&&(tab==='details'||tab==='zones'))watchFields();
  say(stateText(),!!uncertain);
  if(focus&&action(focus)&&!action(focus).disabled)action(focus).focus({preventScroll:true});
  if(prompt)panel.scrollTop=0;
 }
 const commands={
  west:()=>move(-1,0),east:()=>move(1,0),north:()=>move(0,-1),south:()=>move(0,1),
  cw:()=>move(0,0,-90),ccw:()=>move(0,0,90),
  suggest:()=>{
   const p=current('desk','pose');
   propose([step('desk','pose',{...p,x:p.x+200000},'suggestion')],'Review a simulated edit');
  },
  accept:()=>apply(prompt.steps),cancel:()=>{prompt=null;render()},
  visibility:()=>{if(hidden.has(selected))hidden.delete(selected);else hidden.add(selected);render()},
  aisle:()=>{route=!route;render()},
  center:()=>{actor=[...start];paint();say('Avatar returned to its starting point.')},
  undo,redo,
  support:()=>apply([step(selected,'support',true)]),
  lock:()=>apply([step(selected,'lock',!current(selected,'lock'))]),
  set:()=>{
   const changes=[['label',$('#objectLabel').value.trim()],['note',$('#objectNote').value]]
    .filter(([field,value])=>current(selected,field)!==value).map(([field,value])=>step(selected,field,value));
   if(changes.length)apply(changes);
   else{pending?.();render();say('No changes to apply.')}
  },
  discardInput:()=>{pending?.();render();panel.querySelector('input')?.focus()},
  setZone:()=>{
   const [x,z,w,d]=[0,1,2,3].map(i=>Math.round($('#measure'+i).valueAsNumber*10000));
   apply([step(zoneId,'zone',{label:$('#zoneName').value.trim(),x,z,w,d})]);
  },
  removeZone:()=>apply([step(zoneId,'zone',null)]),
  export:download,
  commit:()=>ownerPort?save(!!uncertain):download(),
  reload:()=>{prompt={type:'reload',title:'Replace this draft with the saved layout?'};render()},
  revert:()=>{prompt={type:'revert',title:'Restore the previous layout as a new revision?'};render()},
  confirm:async()=>{
   if(prompt.type==='exit'){close();return}
   if(prompt.type==='revert'){
    apply(saved.inverse.map(s=>step(s.id,s.field,s.value,'revert')));
    await save();return;
   }
   busy=true;
   try{
    const answer=await ownerPort.request({verb:'read'});
    if(!guard())return;
    if(answer.status!=='ok'){close();return}
    revision(answer);
   }finally{busy=false;render()}
  },
  resolve:()=>{
   if(!prompt.choices.includes('mine'))return commands.confirm();
   applySteps(r0,prompt.latest.document,past.flat().filter((_,i)=>prompt.choices[i]==='mine'),actor,saved.device);
   return save(false,{head:prompt.latest.head,choices:prompt.choices});
  }
 };
 aside.onchange=e=>{
  if(blocked()||!guard())return;
  if(e.target===selector)select(selector.value);
  if(e.target.id==='step')increment=Number(e.target.value);
  if(e.target.id==='zones'){zoneId=e.target.value;render()}
  if(e.target.type==='file')void load(e.target);
 };
 aside.onclick=async event=>{
  const b=event.target.closest('[data-do]');
  if(!b||b.disabled||!guard()||busy)return;
  const cmd=b.dataset.do;
  if(b.hasAttribute('data-tab')){tab=cmd;render();panel.scrollTop=0;return}
  try{await commands[cmd]()}catch(e){if(guard())say(e.message||'Unable to complete this change.',true)}
 };
 root.addEventListener('keydown',e=>{
  if(!guard()||busy||uncertain||['INPUT','TEXTAREA','SELECT'].includes(e.target.tagName))return;
  if(e.key==='Escape'&&prompt){e.preventDefault();commands.cancel();return}
  if(prompt)return;
  const key=e.key.toLowerCase();
  if((e.ctrlKey||e.metaKey)&&['y','z'].includes(key)){
   e.preventDefault();
   if(pending){say(pendingMessage,true);return}
   checked(key==='y'||e.shiftKey?redo:undo);
  }
 },{signal});
 signal.addEventListener('abort',()=>{link?.stop();past=[];future=[];uncertain=prompt=doc=saved=null},{once:true});
 if(moved&&!saved.head&&!ownerPort)apply([step('desk','pose',{x:200000,z:0,yaw:0},'suggestion')]);
 else render();
 selector.focus({preventScroll:true});
 return {dismiss(){
  if(pending){say(pendingMessage,true);return false}
  if(busy){say('Wait for the current operation to finish.',true);return false}
  if(uncertain){say('Check the outstanding save before closing.',true);return false}
  if(!dirty())return true;
  prompt={type:'exit',title:'Discard unsaved changes?'};render();return false;
 }};
}
