// Synthetic offline driver only. The fixture supplies observed image points,
// not a live contact detector. Pose samples exercise DDD's MediaPipe adapter.
export function trialGrant(data,scenario,session='offline-1'){
 const {corners,checks,flat,...geometry}=data[scenario==='mirror'?'mirror':'floor'];
 return {owner:'fixture',site:'office',profile:'owner',device:'lab',room:'Studio 01',revision:'R1',
  actor:'sample',camera:'virtual',lens:'fixed',zoom:1,lease:'isolated',session,
  exclusive:true,approved:true,previousReleased:true,untilMs:60000,purpose:'studio-motion',geometry};
}
export function measure(data,grant,measuredMs){
 return {grant,measuredMs,independent:true,floor:structuredClone(data[grant.geometry.mirrored?'mirror':'floor'])};
}

function simulatedPose(rig,index,feet){
 const points=rig.points(rig.sample('Walk',index%22/22));
 const world=Array.from({length:33},()=>({x:0,y:-1.63,z:-.11}));
 for(let k=0;k<2;k++){
  const side=k?-1:1;
  world[7+k]={x:.08*side,y:-1.63,z:0};
  for(const [j,n] of [[11,5],[13,6],[15,7],[19,8],[23,9],[25,10],[27,11],[29,11],[31,12]]){
   const [x,y,z]=points[n+k*8];
   world[j+k]={x,y:-y,z:-z};
  }
 }
 const frame=world.map(p=>({x:.5+p.x*.28,y:.98+p.y*.5,visibility:.98,presence:.99}));
 for(let j=0;j<4;j++)[frame[29+j].x,frame[29+j].y]=feet[j];
 return {worldLandmarks:[world],landmarks:[frame]};
}

export function trialFrame(data,rig,grant,scenario,i){
 const route=data.routes[scenario==='hidden'?'raised':scenario]??data.routes.open;
 const [yaw,...feet]=route[scenario==='stationary'?0:i];
 const capturedMs=100+i*50,frameId=i+1,marks=measure(data,grant,capturedMs).floor.corners;
 const sample={capturedMs,frameId,grant,actor:grant.actor,live:true,people:1,overlap:false,
  shift:false,marks,marksMs:capturedMs,stance:'standing',surface:'flat',yaw,
  result:{...simulatedPose(rig,i,feet),capturedMs,frameId,session:grant.session},
  contacts:[0,1].map(side=>({side,frameId,capturedMs,
   source:'observed',onPlane:true,visible:true,support:true,confidence:.97}))};
 if(i>=40&&i<58){
  if(scenario==='raised')sample.contacts[0].support=false;
  if(scenario==='hidden')sample.result.landmarks[0][32].visibility=.1;
  if(scenario==='overlap'){sample.people=2;sample.overlap=true}
  if(scenario==='poster')sample.live=false;
  if(scenario==='frozen')sample.frameId=40;
  if(scenario==='bump')for(const mark of marks)mark.pixel[0]+=8;
 }
 return sample;
}
