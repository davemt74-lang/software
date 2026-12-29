// Offline comparison for the prepared Studio 01 fixture only. current() must
// read an already-authorized, local snapshot or return null on lost access.
// This module has no transport, persistence, actual scan or grant mechanism.
import {studioLayout} from './ddd-studio-package-v1.js';

const reviews=new WeakMap();
const keys=['shiftUm','yawDeg'];
const scopeIds=['owner','profile','vault','site','room','device'];
const refKeys=['revision','digest'];
const ident=value=>typeof value==='string'&&/^[A-Za-z0-9][A-Za-z0-9_-]{0,95}$/.test(value);
const digest=value=>typeof value==='string'&&/^[0-9a-f]{64}$/.test(value);
const positive=value=>Number.isSafeInteger(value)&&value>0;

function requireValue(value){
 if(!value)throw new Error('Studio 01 review is invalid or no longer current.');
}

function exact(record,names){
 requireValue(record&&typeof record==='object'&&Object.getPrototypeOf(record)===Object.prototype&&
  Reflect.ownKeys(record).length===names.length);
 for(const name of names){
  const field=Object.getOwnPropertyDescriptor(record,name);
  requireValue(field?.enumerable&&Object.hasOwn(field,'value'));
 }
}

// Compare against the bounded shape rebuilt from the pinned reference.
// This accepts reordered object maps, rejects unrelated rights or extra data,
// and never traverses arbitrary subtrees added by a candidate.
function match(data,expected){
 if(!expected||typeof expected!=='object')return requireValue(data===expected);
 if(Array.isArray(expected)){
  requireValue(Array.isArray(data)&&Object.getPrototypeOf(data)===Array.prototype&&
   data.length===expected.length&&Reflect.ownKeys(data).length===expected.length+1);
  for(let i=0;i<expected.length;i++){
   const item=Object.getOwnPropertyDescriptor(data,i);
   requireValue(item?.enumerable&&Object.hasOwn(item,'value'));
   match(item.value,expected[i]);
  }
 }else{
  exact(data,Object.keys(expected));
  for(const name of Object.keys(expected))match(data[name],expected[name]);
 }
}

function freeze(data){
 if(data&&typeof data==='object'){
  Object.values(data).forEach(freeze);
  Object.freeze(data);
 }
 return data;
}

function revision(ref){
 exact(ref,refKeys);
 requireValue(positive(ref.revision)&&digest(ref.digest));
 return {revision:ref.revision,digest:ref.digest};
}

// The device in scope is the reviewer. The authoring device on each field
// can differ. Predecessors are verified, undeleted revisions of this room.
function snapshot(current){
 const state=current();
 exact(state,['scope','deleted','head','layoutSha256','predecessors','devices']);
 const {scope,deleted,head,layoutSha256,predecessors,devices}=state;
 exact(scope,[...scopeIds,'generation','permission']);
 requireValue(deleted===false&&digest(layoutSha256)&&scopeIds.every(k=>ident(scope[k]))&&
  positive(scope.generation)&&positive(scope.permission));
 const confirmed=revision(head);
 requireValue(Array.isArray(devices)&&devices.length<=64&&devices.includes(scope.device)&&
  Array.from(devices).every(ident)&&new Set(devices).size===devices.length);
 requireValue(Array.isArray(predecessors)&&predecessors.length<=1024);
 const history=Array.from(predecessors,revision);
 requireValue(history.every(ref=>ref.revision<confirmed.revision)&&
  new Set(history.map(ref=>ref.revision)).size===history.length);
 return {scope:{...scope},head:confirmed,layoutSha256,predecessors:history,devices:[...devices]};
}

function candidate(reference,state,input,source){
 exact(input,['scope','source','parent','fields','layout']);
 match(input.scope,state.scope);
 requireValue(input.source===source);
 const parent=revision(input.parent);
 if(source==='approved')match(parent,state.head);
 else requireValue([state.head,...state.predecessors].some(ref=>
  ref.revision===parent.revision&&ref.digest===parent.digest));
 exact(input.fields,keys);
 requireValue(input.layout&&typeof input.layout==='object');
 const edit=Object.getOwnPropertyDescriptor(input.layout,'edit')?.value;
 exact(edit,keys);
 const rebuilt=studioLayout(reference,edit);
 match(input.layout,rebuilt);
 const cells={};
 for(const key of keys){
  const stamp=input.fields[key];
  exact(stamp,['device','editor','timeMs']);
  requireValue(state.devices.includes(stamp.device)&&stamp.editor===state.scope.owner&&
   Number.isSafeInteger(stamp.timeMs)&&stamp.timeMs>=0);
  cells[key]={source,...stamp,value:rebuilt.edit[key]};
 }
 return {parent,cells,rebuilt};
}

// parent is the exact confirmed reference for approved and the source
// revision for each proposal. The scan column is synthetic in Phase 2.
export async function reviewStudioConflict(reference,current,input){
 const state=snapshot(current);
 exact(input,['approved','mine','scan']);
 const approved=candidate(reference,state,input.approved,'approved');
 const mine=candidate(reference,state,input.mine,'mine');
 const scan=candidate(reference,state,input.scan,'synthetic-scan');
 const bytes=new TextEncoder().encode(JSON.stringify(approved.rebuilt));
 const hash=await crypto.subtle.digest('SHA-256',bytes);
 requireValue(Array.from(new Uint8Array(hash),b=>b.toString(16).padStart(2,'0')).join('')===state.layoutSha256);
 match(snapshot(current),state);
 const fields=[];
 for(const key of keys){
  const a=approved.cells[key],m=mine.cells[key],s=scan.cells[key];
  if(a.value===m.value&&m.value===s.value)continue;
  fields.push({id:'desk.'+key,approved:a,mine:m,scan:s,disputed:m.value!==s.value});
 }
 const review=freeze({objectId:'desk',parent:state.head,
  origins:{mine:mine.parent,scan:scan.parent},fields});
 reviews.set(review,{reference,state,current,approved:approved.rebuilt});
 return review;
}

// Every changed field needs an explicit decision, including one-sided edits.
// A single unresolved field withholds the entire prepared layout.
export function resolveStudioConflict(review,choices){
 const pending=reviews.get(review);
 requireValue(pending);
 const {reference,state,current,approved}=pending;
 try{match(snapshot(current),state)}catch{
  reviews.delete(review);
  requireValue(false);
 }
 const ids=review.fields.map(f=>f.id);
 exact(choices,ids);
 const edit={...approved.edit},unresolved=[];
 for(const field of review.fields){
  const choice=choices[field.id];
  requireValue(['keep-mine','accept-proposed','unresolved'].includes(choice));
  if(choice==='unresolved')unresolved.push(field.id);
  else edit[field.id.slice('desk.'.length)]=field[choice==='keep-mine'?'mine':'scan'].value;
 }
 if(unresolved.length)return freeze({state:'unresolved',unresolved});
 reviews.delete(review);
 if(keys.every(k=>edit[k]===approved.edit[k]))return freeze({state:'unchanged'});
 // Carry the displayed evidence for independent validation at the private writer.
 return freeze({state:'prepared',scope:state.scope,fields:review.fields,parent:review.parent,origins:review.origins,
  decisions:{...choices},layout:studioLayout(reference,edit)});
}
