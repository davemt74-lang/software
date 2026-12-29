// Studio 01 only. Synthetic, room-space XYZ in meters. Landmarks are displacements
// from fixed corners; positions are absolute observations with explicit identities.
// No live inputs, storage, timers or publication. A replay covers one proposed change.
const screens=['monitorLeft','monitorRight'];
const subjects=['desk',...screens];
const group=['desk',...screens,'drawers','keyboard','lamp','deskPlant'];
const corners=['nw','ne','sw'];
const pending=new WeakMap();
const record=o=>o!==null&&typeof o==='object'&&!Array.isArray(o);
const vector=(v,n=3)=>Array.isArray(v)&&v.length===n&&Array.from(v).every(Number.isFinite);
const length=v=>Math.hypot(...v);
const difference=(a,b)=>a.map((x,i)=>x-b[i]);
const near=(a,b)=>length(difference(a,b))<=.005;

// Copy just the numeric evidence. Normalize key order before comparing retries.
function readings(values,keys){
 if(!record(values)||Object.keys(values).some(k=>!keys.includes(k)))return null;
 const out={};
 for(const k of keys){
  if(!Object.hasOwn(values,k))continue;
  const v=values[k];
  if(!vector(v))return null;
  out[k]=Object.freeze([...v]);
 }
 return Object.freeze(out)
}

function snapshot(frame){
 if(!record(frame))return null;
 const {seq,timeMs}=frame;
 if(!Number.isSafeInteger(seq)||seq<0||!Number.isSafeInteger(timeMs)||timeMs<0)return null;
 const landmarks=readings(frame.landmarks,corners);
 const positions=readings(frame.positions,subjects);
 return landmarks&&positions&&Object.freeze({seq,timeMs,landmarks,positions})
}

// The verified loader supplies this graph. Reject reparenting and stale object
// IDs before a replay can suggest moving anything in the copy.
function checkDraft(draft){
 const o=draft?.objects;
 if(draft?.kind!=='draft'||draft.id!=='studio01'||!record(o)||
    group.some(k=>o[k]?.id!==k||!vector(o[k].position)||o[k].parentId!==(k==='desk'?null:'desk'))||
    !vector(o.desk.block,4)||Object.keys(o).some(k=>!group.includes(k)&&o[k]?.parentId==='desk')){
  throw new TypeError('Studio 01 needs a fresh private draft.')
 }
}

// Synthetic fixture tolerances only. A coherent shift latches even if a later
// frame looks stationary. An invalid or partial registration cannot prove a move.
function alignment({landmarks}){
 const points=Object.values(landmarks);
 if(points.length!==corners.length)return 'unknown';
 if(points.every(p=>length(p)<=.005))return 'steady';
 if(points.every(p=>length(p)>=.02&&near(p,points[0])))return 'shift';
 return 'unknown'
}

function assess({positions},objects){
 if(!positions.desk)return null;
 const visible=screens.filter(id=>positions[id]);
 if(!visible.length)return null;
 const delta=difference(positions.desk,objects.desk.position);
 if(visible.some(id=>!near(difference(positions[id],objects[id].position),delta)))return null;
 if(length(delta)<=.005)return {decision:visible.length===2?'unchanged':'unresolved',visible,delta};
 // Phase 1 rehearses a small sideways shift. Leave arbitrary changes to the editor.
 if(visible.length!==2||Math.abs(delta[0])<.02||Math.abs(delta[0])>.25||
    Math.abs(delta[1])>1e-6||Math.abs(delta[2])>1e-6)return null;
 return {decision:'propose',visible,delta:[Math.round(delta[0]*1e6)/1e6,0,0]}
}

export function replayStudio(draft,frames){
 pending.delete(draft);
 checkDraft(draft);
 const bySeq=new Map();
 let firstMs=null,lastMs=null;
 function result(decision,reason,visible=[],proposal=null){
  const unresolved=screens.filter(id=>!visible.includes(id));
  return Object.freeze({decision,reason,frameCount:bySeq.size,firstMs,lastMs,
   visible:Object.freeze(visible),unresolved:Object.freeze(unresolved),proposal})
 }
 const uncertain=reason=>result('inconclusive',reason);
 // Bound input explicitly instead of silently dropping early evidence.
 if(!Array.isArray(frames)||frames.length>4096)return uncertain('Invalid replay size.');
 for(const source of frames){
  const frame=snapshot(source);
  if(!frame)return uncertain('Invalid synthetic observation.');
  const prior=bySeq.get(frame.seq);
  if(prior&&JSON.stringify(prior)!==JSON.stringify(frame))return uncertain('Conflicting frame identity.');
  bySeq.set(frame.seq,frame)
 }
 const ordered=[...bySeq.values()].sort((a,b)=>a.seq-b.seq);
 firstMs=ordered[0]?.timeMs??null;
 lastMs=ordered.at(-1)?.timeMs??null;
 if(ordered.some((f,i)=>f.seq!==i||i>0&&(f.timeMs<=ordered[i-1].timeMs||f.timeMs-ordered[i-1].timeMs>500))){
  return uncertain('Missing or discontinuous replay evidence.')
 }
 const states=ordered.map(alignment);
 if(states.includes('shift'))return result('realign','Fixed landmarks shifted. Check camera alignment.');
 if(states.includes('unknown'))return uncertain('Fixed landmarks cannot confirm alignment.');
 if(ordered.length<2)return uncertain('Two distinct frames are required.');
 const observations=ordered.map(f=>assess(f,draft.objects));
 if(observations.includes(null))return uncertain('The object observations do not agree.');
 const end=observations.at(-1);
 const same=o=>o.decision===end.decision&&o.visible[0]===end.visible[0]&&near(o.delta,end.delta);
 // Permit an initial unchanged lead-in, followed by a sustained single change.
 const change=observations.findIndex(o=>o.decision!=='unchanged');
 if(!same(observations.at(-2))||!observations.slice(Math.max(0,change)).every(same)){
  return uncertain('The change is not stable across frames.')
 }
 if(end.decision==='unchanged')return result('unchanged','The observed layout is stable.',end.visible);
 if(end.decision==='unresolved')return result('unresolved','One monitor is hidden. Keep both records.',end.visible);
 const proposal=Object.freeze({delta:Object.freeze(end.delta),ids:Object.freeze([...group])});
 const review=result('propose','Review the desk and its attached items.',end.visible,proposal);
 pending.set(draft,{review,before:JSON.stringify(draft)});
 return review
}

// Explicit approval operates once, on the very draft that was reviewed. Never
// replace the sample, modify the original, or move children again via a parent.
export function approveStudio(draft,review){
 const previous=pending.get(draft);
 if(!previous||previous.review!==review)throw new Error('No current proposal for this draft.');
 // A failed freshness check also consumes the proposal. Undoing a change must
 // not make a previously rejected approval eligible again.
 pending.delete(draft);
 if(previous.before!==JSON.stringify(draft))throw new Error('Draft changed. Replay before approval.');
 const copy=structuredClone(draft);
 const dx=review.proposal.delta[0];
 for(const id of review.proposal.ids){
  const item=copy.objects[id];
  item.position[0]+=dx;
  if(item.block)item.block[0]+=dx
 }
 return copy
}
