// All draft data lives in this editor session. Sensor and automation paths are absent.
import {poseLayout,checkPlacement,checkMove} from './ddd-studio-motion-v1.js';

export const start=[520000,1390000,7];
export const blank=()=>({poses:{},marks:{},zones:{},notes:{}});
export const step=(id,field,value,source='owner')=>({id,field,value,source,at:Date.now()});
export const zero=()=>({x:0,z:0,yaw:0});
const valid=(ok,msg='Unsupported change. The room is unchanged.')=>{if(!ok)throw Error(msg)};
const plain=v=>v&&Object.getPrototypeOf(v)===Object.prototype;
const label=(v,n)=>typeof v==='string'&&[...v].length<=n&&!/[\p{C}\p{Zl}\p{Zp}]/u.test(v)&&!/[\p{Zs}]/u.test(v.replaceAll(' ',''));
export function valueOf(doc,id,field){
 if(field==='pose')return doc.poses[id]??zero();
 if(field==='zone')return doc.zones[id]??null;
 if(field==='note')return doc.notes[id]??'';
 return doc.marks[id+'.'+field]?.value??(field==='label'?'':false);
}
export function supportLock(doc,r0,id){
 return Object.keys(r0.objects).find(k=>(k===id||r0.objects[k].parentId===id)&&valueOf(doc,k,'lock'));
}
export function ambiguous(zones,id){
 const a=zones[id];
 return Object.entries(zones).some(([other,b])=>other!==id&&2*Math.abs(a.x-b.x)<a.w+b.w&&2*Math.abs(a.z-b.z)<a.d+b.d);
}
export function applySteps(r0,base,steps,actor=start,device='This device'){
 const doc=structuredClone(base);
 valid(Array.isArray(steps)&&steps.length<=64,'Save or undo a change before adding more.');
 for(const s of steps){
  const {id,field,at,source}=s;
  const value=structuredClone(s.value);
  valid(Number.isSafeInteger(at)&&at>=0&&['owner','import','suggestion','revert'].includes(source));
  valid(typeof id==='string'&&(field==='zone'?/^zone([1-9]|1[0-6])$/.test(id):Object.hasOwn(r0.objects,id)));
  const mark={value,at,source,device,authority:'owner',uncertainty:'digital-only'};
  if(field==='pose'){
   valid(r0.objects[id].block&&plain(value));
   const locked=supportLock(doc,r0,id);
   valid(!locked,'Unlock the object or its attached item before moving it.');
   const target={...doc.poses,[id]:value};
   checkMove(r0,doc.poses,target,actor);
   if(actor!==start)checkMove(r0,doc.poses,target,start);
   if(!value.x&&!value.z&&!value.yaw)delete target[id];
   doc.poses=target;
   for(const [child,obj] of Object.entries(r0.objects)){
    if(obj.parentId===id)doc.marks[child+'.pose']={...mark,source:'support',authority:'derived'};
   }
  }else if(field==='zone'){
   if(value===null)delete doc.zones[id];
   else{
    valid(plain(value)&&Object.keys(value).sort().join()==='d,label,w,x,z');
    const {x,z,w,d}=value;
    valid(label(value.label,48)&&value.label.trim()&&[x,z,w,d].every(Number.isSafeInteger)&&w>0&&d>0&&
     2*Math.abs(x)+w<=5880000&&2*Math.abs(z)+d<=4380000,'Name the zone and keep it inside the floor.');
    doc.zones[id]=value;
   }
  }else if(field==='label'||field==='note'){
   valid(label(value,field==='label'?48:1000),'Use printable text within the field limit.');
   if(field==='note'){if(value)doc.notes[id]=value;else delete doc.notes[id]}
  }else valid(typeof value==='boolean'&&(field==='lock'||(field==='support'&&r0.objects[id].parentId==='desk')));
  doc.marks[id+'.'+field]=mark;
 }
 checkPlacement(poseLayout(r0,doc.poses),actor);
 return doc;
}

// Import only inert, losslessly representable room labels. The record IDs are
// local objects of this exact room. No area in camera pixels becomes a floor zone.
export function inventorySteps(input,r0,room){
 const check=v=>valid(v,'This inventory cannot be imported in full. The previous layout is intact.');
 check(plain(input)&&Array.isArray(input.objects)&&Array.isArray(input.areas)&&
  input.objects.length<=32&&input.areas.length<=16&&room&&input.room===room);
 check(input.objects.length===input.objectCount&&input.areas.length===input.areaCount);
 const ids=new Set(),steps=[];
 for(const entry of input.objects){
  check(plain(entry)&&typeof entry.id==='string'&&!ids.has(entry.id)&&Object.hasOwn(r0.objects,entry.id));
  check(label(entry.label,48)&&entry.label.trim()&&entry.parentId===r0.objects[entry.id].parentId);
  ids.add(entry.id);
  steps.push(step(entry.id,'label',entry.label,'import'));
 }
 for(const area of input.areas){
  check(plain(area)&&area.space==='studio01-floor-um'&&typeof area.id==='string'&&
   /^zone([1-9]|1[0-6])$/.test(area.id)&&!ids.has(area.id));
  ids.add(area.id);
  const {label,x,z,w,d}=area;
  steps.push(step(area.id,'zone',{label,x,z,w,d},'import'));
 }
 check(steps.length===ids.size&&ids.size>0);
 return steps;
}

// A user-initiated request may open an external record only in its authorized
// controller. Never persist the binding or contents in the scene or export.
export function surfaceAction(host,room,head,id,current,signal,remove){
 let active=true,ticket,timer;
 const stop=()=>{
  if(!active)return;
  active=false;clearInterval(timer);signal.removeEventListener('abort',stop);
  try{if(ticket)host.cancel(ticket)}catch{}finally{remove()}
 };
 const valid=()=>{
  try{return active&&!signal.aborted&&current()&&host.valid(ticket,room,head,id)===true}
  catch{return false}
 };
 try{
  if(signal.aborted||!current()){stop();return null}
  ticket=host.reference(room,head,id);
  if(!ticket||!valid()){stop();return null}
 }catch{stop();return null}
 timer=setInterval(()=>{if(!valid())stop()},150);
 signal.addEventListener('abort',stop,{once:true});
 return {stop,open(){
  try{if(valid())return host.open(ticket,room,head,id);return false}
  catch{stop();return false}
  finally{if(!valid())stop()}
 }};
}
