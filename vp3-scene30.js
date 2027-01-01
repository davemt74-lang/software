// VP3 shared scene v1. Image coordinates are raw (unmirrored), clocks are seconds.
// No camera access, account identity or persistence in this module.
(function(root){
'use strict'
const finite=Number.isFinite, dist=(a,b)=>Math.hypot(...a.map((v,i)=>v-b[i]))
function visible(p,min=.55){
 return p && finite(p.x)&&finite(p.y)&&p.x>=0&&p.x<=1&&p.y>=0&&p.y<=1&&p.visibility>=min
}
function tracker(){
 let tracks,epoch=0,swap,last,reason,seq
 function reset(reverse=false){
  epoch++;tracks=null;last=-Infinity;reason='';swap=!!reverse;seq=0
 }
 reset()
 function update(result,t,aspect){
  const wait=(s,lock=!!tracks)=>{
   if(lock&&!reason)reason=s
   return {out:[null,null],uncertain:true,blocked:!!reason,reason:reason||s,epoch}
  }
  if(reason)return wait(reason)
  if(!finite(t)||t<=last||!finite(aspect)||aspect<=0)return wait('Stale frame')
  if(tracks&&(t-last>.65||Math.abs(aspect/tracks[0].aspect-1)>.015))return wait('Camera interrupted')
  last=t
  const raw=result?.landmarks||[]
  if(raw.length!==2)return wait(raw.length>2?'Extra person':'Show two people',!!tracks||raw.length>2)
  const poses=raw.map((landmarks,i)=>{
   const world=result.worldLandmarks?.[i],ids=[11,12,23,24]
   if(landmarks?.length!==33||world?.length!==33||!ids.every(j=>visible(landmarks[j],.35)&&
      [world[j]?.x,world[j]?.y,world[j]?.z].every(finite)))return null
   const avg=k=>ids.reduce((s,j)=>s+landmarks[j][k]/4,0)
   const size=Math.hypot((landmarks[11].x+landmarks[12].x-landmarks[23].x-landmarks[24].x)*aspect/2,
    (landmarks[11].y+landmarks[12].y-landmarks[23].y-landmarks[24].y)/2)
   if(size<.05||avg('visibility')<.5)return null
   return {t,aspect,size,x:avg('x'),y:avg('y'),confidence:avg('visibility'),state:'person',landmarks,world}
  })
  if(poses.some(p=>!p))return wait('Torso hidden')
  poses.sort((a,b)=>swap?b.x-a.x:a.x-b.x)
  if(Math.abs(poses[1].x-poses[0].x)<Math.max(.085,.48*(poses[0].size+poses[1].size)/aspect))return wait('People overlap')
  for(const [i,p] of poses.entries()){
   const q=tracks?.[i]
   const dt=q?t-q.t:0
   if(q){
    const cost=a=>Math.hypot((a.x-q.x-q.v*Math.min(.2,dt))*aspect,a.y-q.y)
    if(cost(p)>.12+.55*dt||cost(p)+.035>=cost(poses[1-i])||Math.abs(Math.log(p.size/q.size))>.52)
      return wait('Identity uncertain')
   }
   p.v=q?Math.max(-.8,Math.min(.8,.6*q.v+.4*(p.x-q.x)/dt)):0
   p.track=i?'B':'A';p.epoch=epoch;p.seq=seq+1
  }
  seq++;tracks=poses
  return {out:poses,uncertain:false,blocked:false,reason:'',epoch}
 }
 return {update,reset}
}
function project(h,[x,y]){
 const d=h[6]*x+h[7]*y+1
 return [(h[0]*x+h[1]*y+h[2])/d,(h[3]*x+h[4]*y+h[5])/d]
}
function fit(points,dest){
 const a=points.flatMap(([x,y],i)=>{
  const [u,v]=dest[i]
  return [[x,y,1,0,0,0,-x*u,-y*u,u],[0,0,0,x,y,1,-x*v,-y*v,v]]
 })
 for(let i=0;i<8;i++){
  let k=i
  for(let j=i+1;j<8;j++)if(Math.abs(a[j][i])>Math.abs(a[k][i]))k=j
  if(Math.abs(a[k][i])<1e-8)throw Error('Floor marks too close')
  ;[a[k],a[i]]=[a[i],a[k]]
  a[i]=a[i].map(v=>v/a[i][i])
  for(let j=0;j<8;j++)if(j!==i)a[j]=a[j].map((v,l)=>v-a[i][l]*a[j][i])
 }
 return a.map(r=>r[8])
}
function calibrate({width,depth,points,aspect,roomId='local',revision=1}){
 if(![width,depth,aspect].every(finite)||Math.min(width,depth)<.5||Math.max(width,depth)>30||aspect<.2||aspect>5||
    !Array.isArray(points)||points.length!==5||!points.every(p=>Array.isArray(p)&&p.length===2&&p.every(x=>finite(x)&&x>=0&&x<=1))||
    !Number.isSafeInteger(revision)||revision<1||typeof roomId!=='string'||!roomId||roomId.length>80)
  throw Error('Enter measured dimensions and mark all five points')
 const c=points.slice(0,4)
 for(let i=0;i<4;i++){
  const [x,y]=c[i],[u,v]=c[(i+1)%4],[s,t]=c[(i+2)%4]
  if((u-x)*(t-y)-(v-y)*(s-x)<.015)throw Error('Mark a clear rectangle clockwise in the same physical order')
 }
 const h=fit(c,[[0,0],[width,0],[width,depth],[0,depth]])
 const error=dist(project(h,points[4]),[width/2,depth/2])
 if(!finite(error)||error>Math.min(.13,.06*Math.min(width,depth)))throw Error('Center check failed. Verify all five marks')
 return {roomId,revision,version:1,unit:'m',origin:'far-left',width,depth,points:points.map(p=>p.slice()),aspect,h,error}
}
function foot(view,map){
 if(!map||!view||!finite(view.aspect)||Math.abs(view.aspect/map.aspect-1)>.015)return null
 const feet=[0,1].map(i=>{
  const [ankle,heel,toe]=[27,29,31].map(j=>view.landmarks[j+i])
  if(![ankle,heel,toe].every(p=>visible(p)))return null
  const a=project(map.h,[(heel.x+toe.x)/2,(heel.y+toe.y)/2])
  if(!(a[0]>=0&&a[0]<=map.width&&a[1]>=0&&a[1]<=map.depth))return null
  return a
 })
 if(feet.includes(null)||dist(...feet)>1.5)return null
 return feet[0].map((x,i)=>(x+feet[1][i])/2)
}
// Compare fixed high-contrast patches outside visible bodies. A covered or
// featureless background is not evidence that the camera remained stationary.
function guard(ctx,map,views=[]){
 const {width:w,height:h}=ctx.canvas
 const grid=[]
 function masks(out){return out.filter(Boolean).map(v=>{
  const ps=v.landmarks.filter(p=>visible(p,.3)),xs=ps.map(p=>p.x),ys=ps.map(p=>p.y)
  return [Math.min(...xs)-.04,Math.min(...ys)-.04,Math.max(...xs)+.04,Math.max(...ys)+.04]
 })}
 function free(x,y,boxes){return !boxes.some(([l,t,r,b])=>l<=x&&x<=r&&t<=y&&y<=b)}
 function sample(ctx,x,y){
  const d=ctx.getImageData(Math.floor(x*w)-5,Math.floor(y*h)-5,10,10).data
  const a=[]
  for(let j=0;j<d.length;j+=8)a.push((d[j]+2*d[j+1]+d[j+2])/4)
  const avg=a.reduce((s,v)=>s+v,0)/a.length
  return a.map(v=>v-avg)
 }
 const b=masks(views)
 for(let i=1;i<17;i++)for(let j=1;j<12;j++){
  const x=i/17,y=j/12
  if(!free(x,y,b))continue
  const a=sample(ctx,x,y)
  if(Math.max(...a)-Math.min(...a)>34)grid.push({x,y,a})
 }
 if(grid.length<8)throw Error('More background detail needed. Add contrasting marks around the floor')
 return function check(ctx,out=[]){
  if(w!==ctx.canvas.width||h!==ctx.canvas.height||Math.abs(w/h/map.aspect-1)>.015)return false
  const boxes=masks(out)
  let total=0,ok=0
  for(const {x,y,a} of grid){
   if(!free(x,y,boxes))continue
   const b=sample(ctx,x,y)
   total++
   if(b.reduce((s,v,i)=>s+Math.abs(v-a[i]),0)/a.length<14)ok++
  }
  return total>=5&&ok/total>=.72
 }
}
// Match simultaneous, locally captured views. The caller consumes a frame once.
function align(a,b){
 if(!a?.map||!b?.map||a.camera===b.camera||!a.camera||!b.camera||a.camera===undefined||
  ['roomId','revision','width','depth'].some(k=>a.map[k]!==b.map[k])||
  ![a,b].every(v=>v.local&&v.out?.length===2&&finite(v.time)&&finite(v.uncertainty)&&v.uncertainty>=0)||
  Math.abs(a.time-b.time)+a.uncertainty+b.uncertainty>.115)return null
 const [p,q]=[a,b].map(v=>v.out.map(t=>foot(t,v.map)))
 if([...p,...q].includes(null))return null
 const order=p.map(x=>+(dist(x,q[1])<dist(x,q[0])))
 if(order[0]===order[1])return null
 const uncertainty=a.map.error+b.map.error+.06
 if(p.some((x,i)=>{const d=dist(x,q[order[i]])
  return d+uncertainty>.39||d+2*uncertainty>=dist(x,q[1-order[i]])}))return null
 return order.map((j,i)=>({secondary:b.out[j],position:p[i].map((x,k)=>(x+q[j][k])/2),error:uncertainty+dist(p[i],q[j])/2}))
}
const api={tracker,calibrate,foot,guard,align,project,visible}
if(typeof module==='object'&&module.exports)module.exports=api
root.VP3Scene30=api
})(globalThis)
