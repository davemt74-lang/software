// Named R7 bridge. No model download, identity recognition or session persistence.
// Google GNM 69a73d4e70c0, gnm-expression-mapper-v4 90363294a9c1.
// Do not infer channel order from a skeleton index or from an OpenXR enum.
export const rigVersion='vp3.gnm.4.0.r7.1';
export const openXR=Object.freeze(["brow_lowerer_l", "brow_lowerer_r", "cheek_puff_l", "cheek_puff_r", "cheek_raiser_l", "cheek_raiser_r", "cheek_suck_l", "cheek_suck_r", "chin_raiser_b", "chin_raiser_t", "dimpler_l", "dimpler_r", "eyes_closed_l", "eyes_closed_r", "eyes_look_down_l", "eyes_look_down_r", "eyes_look_left_l", "eyes_look_left_r", "eyes_look_right_l", "eyes_look_right_r", "eyes_look_up_l", "eyes_look_up_r", "inner_brow_raiser_l", "inner_brow_raiser_r", "jaw_drop", "jaw_sideways_left", "jaw_sideways_right", "jaw_thrust", "lid_tightener_l", "lid_tightener_r", "lip_corner_depressor_l", "lip_corner_depressor_r", "lip_corner_puller_l", "lip_corner_puller_r", "lip_funneler_lb", "lip_funneler_lt", "lip_funneler_rb", "lip_funneler_rt", "lip_pressor_l", "lip_pressor_r", "lip_pucker_l", "lip_pucker_r", "lip_stretcher_l", "lip_stretcher_r", "lip_suck_lb", "lip_suck_lt", "lip_suck_rb", "lip_suck_rt", "lip_tightener_l", "lip_tightener_r", "lips_toward", "lower_lip_depressor_l", "lower_lip_depressor_r", "mouth_left", "mouth_right", "nose_wrinkler_l", "nose_wrinkler_r", "outer_brow_raiser_l", "outer_brow_raiser_r", "upper_lid_raiser_l", "upper_lid_raiser_r", "upper_lip_raiser_l", "upper_lip_raiser_r", "tongue_out", "tongue_left", "tongue_right", "tongue_up", "tongue_down"]);
const scoreMap={
 _neutral:[], browInnerUp:['inner_brow_raiser_l','inner_brow_raiser_r'],cheekPuff:['cheek_puff_l','cheek_puff_r'],
 jawForward:['jaw_thrust'],jawLeft:['jaw_sideways_left'],jawRight:['jaw_sideways_right'],jawOpen:['jaw_drop'],
 mouthClose:['lips_toward'],mouthLeft:['mouth_left'],mouthRight:['mouth_right'],
 mouthFunnel:['lip_funneler_lb','lip_funneler_lt','lip_funneler_rb','lip_funneler_rt'],
 mouthPucker:['lip_pucker_l','lip_pucker_r'],mouthRollLower:['lip_suck_lb','lip_suck_rb'],
 mouthRollUpper:['lip_suck_lt','lip_suck_rt'],mouthShrugLower:['chin_raiser_b'],mouthShrugUpper:['chin_raiser_t']
};
const paired={browDown:'brow_lowerer',browOuterUp:'outer_brow_raiser',cheekSquint:'cheek_raiser',
 eyeBlink:'eyes_closed',eyeSquint:'lid_tightener',eyeWide:'upper_lid_raiser',
 mouthDimple:'dimpler',mouthFrown:'lip_corner_depressor',mouthLowerDown:'lower_lip_depressor',
 mouthPress:'lip_pressor',mouthSmile:'lip_corner_puller',mouthStretch:'lip_stretcher',
 mouthUpperUp:'upper_lip_raiser',noseSneer:'nose_wrinkler'};
for(const side of ['Left','Right']){
 for(const [key,xr] of Object.entries(paired))scoreMap[key+side]=[xr+'_'+side[0].toLowerCase()];
 // These 8 channels need separate gaze calibration. Never also rotate the eyes.
 for(const dir of ['In','Out','Up','Down'])scoreMap['eyeLook'+dir+side]=[];
}
const requireValid=value=>{if(!value)throw Error('Incompatible motion input')};
const finite=(v,n)=>v?.length===n&&Array.from(v).every(Number.isFinite);
export function faceControls(result,neutral={}){
 const points=result.faceLandmarks,sets=result.faceBlendshapes;
 requireValid(points?.length===1&&points[0].length===478&&sets?.length===1);
 const input=sets[0].categories, seen=new Set(),xr=Object.fromEntries(openXR.map(k=>[k,0]));
 requireValid(input?.length===52);
 for(const {categoryName:key,score} of input){
  requireValid(Object.hasOwn(scoreMap,key)&&!seen.has(key)&&Number.isFinite(score)&&score>=0&&score<=1);
  seen.add(key);
  const base=neutral[key]??0;
  requireValid(Number.isFinite(base)&&base>=0&&base<=1);
  for(const name of scoreMap[key])xr[name]=Math.min(1,Math.max(0,(score-base)/Math.max(.05,1-base)));
 }
 return Object.freeze(xr);
}

// Only use a locally verified converter. Neither zero-padding the identity nor
// truncating a PCA vector performs a refit. Returning null leaves the stock rig.
export function convertExpression(source,local){
 if(local?.rig!==rigVersion||local?.verified!==true)return null;
 const toPca=source?.length===68;
 requireValid(finite(source,toPca?68:383));
 const result=toPca?local.pcaFromXR(Array.from(source),openXR):local.xrFromPca(Array.from(source),openXR);
 requireValid(finite(result,toPca?383:68));
 return Float32Array.from(result);
}
export function refitHead(identity,local){
 if(local?.rig!==rigVersion||local?.verified!==true||!local.refitBody)return null;
 requireValid(finite(identity,253));
 const body=local.refitBody(Array.from(identity));
 requireValid(finite(body,352));return Float32Array.from(body);
}
const names={Hips:'hips',Spine:'spine_1',Spine1:'spine_2',Chest:'spine_3',Neck:'neck',Head:'head'};
const fingers=['Thumb','Index','Middle','Ring','Little'];
const missing=['left_eye','right_eye'];
for(const side of ['left','right']){
 const suffix='.'+side[0].toUpperCase();
 for(const [key,target] of Object.entries({Clavicle:'shoulder',UpperArm:'arm',Forearm:'elbow',Hand:'hand',
  Thigh:'leg',Shin:'knee',Foot:'foot',Toe:'toe_base'}))names[key+suffix]=side+'_'+target;
 for(const finger of fingers){
  const prefix=side+'_hand_'+(finger==='Little'?'pinky':finger.toLowerCase())+'_';
  for(let i=1;i<=3;i++)names[finger+i+suffix]=prefix+i;
  missing.push(prefix+4);
 }
}
export const bodyNames=Object.freeze([...Object.values(names),...missing]);
const inv=([x,y,z,w])=>[-x,-y,-z,w];
function mul([x,y,z,w],[a,b,c,d]){
 return [w*a+d*x+y*c-z*b,w*b+d*y+z*a-x*c,w*c+d*z+x*b-y*a,w*d-x*a-y*b-z*c];
}
function quat(q){requireValid(finite(q,4)&&Math.abs(Math.hypot(...q)-1)<.003);return Array.from(q)}
function axis(q){
 const [x,y,z,w]=q[3]<0?q.map(n=>-n):q;
 const d=Math.hypot(x,y,z),f=d<1e-8?2:2*Math.atan2(d,w)/d;
 return [x*f,y*f,z*f];
}
// Input XYZW local rotations use the stock translation-only bind, in metres.
// Each Body axis is its own world-space neutral bind quaternion. Head's
// world-aligned rotations pass through directly. GNM owns its 24 twist joints.
export function retarget(rig,pose,{variant,bind,controls,metres=1,jaw=null}){
 requireValid(jaw===null&&rig.joints?.length===53&&new Set(rig.joints).size===53&&rig.joints[0]==='Root'
  &&finite(pose,371)&&Number.isFinite(metres)&&metres>0&&['body','head'].includes(variant));
 const body=variant==='body',expected=body?bodyNames:['neck','head','left_eye','right_eye'];
 requireValid(controls?.length===expected.length&&expected.every(n=>controls.includes(n)));
 const byName={};
 for(let i=1;i<53;i++){
  const joint=names[rig.joints[i]];requireValid(joint);
  let q=quat(pose.slice(7*i+3,7*i+7));
  if(joint==='hips')q=mul(quat(pose.slice(3,7)),q);
  byName[joint]=q;
 }
 const rotations=controls.map(name=>{
  const q=byName[name]||[0,0,0,1];
  const b=body?quat(bind?.[name]):null;
  return axis(b?mul(mul(inv(b),q),b):q);
 });
 return {version:rigVersion,variant,rotations,
   translation:[0,1,2].map(i=>(pose[i]-rig.rest[i]+pose[7+i]-rig.rest[7+i])*metres)};
}

// Portable copy for an offline GNM Body reader. The reader must use its own
// verified Bᵀ for each control and joint name. No fitted identity or camera
// data participates. Never label world-space axes as bound GNM rotations.
export function motionCopy(rig,keys){
 requireValid(Array.isArray(keys)&&keys.length>0&&keys.length<=120);
 const identity=Object.fromEntries(bodyNames.map(name=>[name,[0,0,0,1]]));
 const frames=keys.map(k=>{
  requireValid(Number.isSafeInteger(k.ms)&&k.ms>=100&&k.ms<=10000&&typeof k.smooth==='boolean');
  const {rotations,translation}=retarget(rig,k.pose,{variant:'body',controls:bodyNames,bind:identity});
  return {ms:k.ms,smooth:k.smooth,translation,rotations};
 });
 return {format:'vp3.gnm.motion.1',rig:rigVersion,actor:'ddd-human-v1',target:'GNM Body 4.0',
   axes:'world-aligned',space:'local',rotation:'axis-angle radians',units:'metres',time:'ms',
   face:'neutral',eyes:'neutral',controls:bodyNames,frames};
}
