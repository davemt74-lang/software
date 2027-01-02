// VP3 shared scene v3 (R32). Image coordinates are raw (unmirrored), clocks are seconds.
// No camera access, account identity or persistence in this module.
(function(root){
'use strict'
const finite=Number.isFinite, dist=(a,b)=>Math.hypot(...a.map((v,i)=>v-b[i]))
function visible(p,min=.55){
 return p && finite(p.x)&&finite(p.y)&&p.x>=0&&p.x<=1&&p.y>=0&&p.y<=1&&p.visibility>=min
}
// Legacy callers require a sticky stop on every non-pair frame. Both paths
// share the same assignment logic, but partner sessions also consume view B.
function tracker(){
 const pair=tracking31(true)
 return {reset:pair.reset,update:(result,t,aspect)=>pair.update({result,t,aspect})}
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
 return {roomId,revision,version:2,unit:'m',up:'Y',origin:'far-left',width,depth,points:points.map(p=>p.slice()),aspect,h,error}
}
// An image projection is a ground measurement only if the shoe has support.
// Keep raw observations separate from settled contact. Never extrapolate a
// missing foot from body height, the partner, or the renderer's ground plane.
function ground32(view,map,prior){
 const unknown={state:'unknown',position:null,uncertainty:null,feet:[null,null],observed:[null,null],settling:[null,null]}
 if(!map?.h||!view?.landmarks||view.rescue32||!finite(view.aspect)||Math.abs(view.aspect/map.aspect-1)>.015)return unknown
 const cam=lens(map)
 const clear=j=>visible(view.landmarks[j])&&(view.landmarks[j].presence??1)>.5&&
  !['unknown','estimate'].includes(view.joint31?.[j]?.source)&&xyz(view.world?.[j]).every(finite)
 const height=v=>cam?cam.toRoom(v)[1]:-v[1]
 const lift=[0,1].map(k=>{
  const ids=[29+k,31+k]
  return ids.every(clear)?height(mean(...ids.map(j=>xyz(view.world[j])))):null
 })
 const observed=[0,1].map(i=>{
  const [heel,toe]=[29,31].map(j=>view.landmarks[j+i])
  if(!clear(27+i)||lift[i]==null)return null
  if(lift[1-i]!=null){
   if(lift[i]-lift[1-i]>.075)return null
  }else if(clear(28-i)&&height(xyz(view.world[27+i]))-height(xyz(view.world[28-i]))>.10)return null
  const a=project(map.h,[(heel.x+toe.x)/2,(heel.y+toe.y)/2])
  return inside(map,a)?a:null
 })
 if(observed.every(Boolean)&&dist(...observed)>1.5)return unknown
 // Release promptly on a slide. Reacquire after two stable measurements.
 // A small dead band at rest prevents detector jitter from moving the plant.
 const dt=view.t-prior?.t
 const old=dt>0&&dt<=.30&&prior?.floor===map?prior.support32:null
 const settling=[null,null]
 const feet=observed.map((p,i)=>{
  if(!p)return null
  const point=old?.feet[i],raw=old?.observed[i]
  if(point&&dist(p,point)<=.025)return point.slice()
  if(old&&(!point||!raw||dist(p,point)>.065)){
   const still=raw&&dist(raw,p)<.035
   settling[i]=still?(old.settling[i]??prior.t):view.t
   if(view.t-settling[i]<.085)return null
  }
  return p
 })
 const state=feet.every(Boolean)?'both':feet[0]?'left':feet[1]?'right':'unknown'
 const position=state==='both'?mean(...feet):feet[0]||feet[1]
 const uncertainty=position?Math.hypot(map.error,state==='both'?.035:.14):null
 return {feet,observed,settling,state,position,uncertainty}
}
// Legacy alignment requires two feet. The tracker also exposes one-foot
// support with a wider uncertainty interval, never as a two-foot midpoint.
function foot(view,map){
 const s=ground32(view,map)
 return s.state==='both'?s.position:null
}
function settle32(view,prior){
 if(!view)return null
 const support32=ground32(view,view.floor,prior)
 return {...view,rawXZ32:view.xz,xz:support32.position,support32}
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
// Room coordinates are metres, +X to the right, +Y up, +Z toward the
// primary camera. World pose deltas from the detector are camera-relative.
const add=(a,b)=>a.map((x,i)=>x+b[i]),sub=(a,b)=>a.map((x,i)=>x-b[i]),mul=(a,k)=>a.map(x=>x*k)
const dot=(a,b)=>a.reduce((s,x,i)=>s+x*b[i],0),norm=a=>Math.hypot(...a),unit=a=>mul(a,1/(norm(a)||1))
const cross=([a,b,c],[d,e,f])=>[b*f-c*e,c*d-a*f,a*e-b*d],xyz=p=>[p?.x,p?.y,p?.z]
const mean=(a,b)=>mul(add(a,b),.5),mid=(w,i)=>mean(xyz(w[i]),xyz(w[i+1]))
const inside=(m,[x,z])=>x>=0&&x<=m.width&&z>=0&&z<=m.depth

// Recover the plane's camera projection under a centred square-pixel lens.
// Perspective, a right-handed frame and a held-out elevated point are separate
// tests. An affine floor can still be useful for horizontal positions.
function lens(map){
 if(!map?.h||map.h.length!==8||!map.h.every(finite))return null
 const [a,b,c,d,e,f,g,h]=map.h,ar=map.aspect
 const columns=[[e-f*h,f*g-d,d*h-e*g],[c*h-b,a-c*g,b*g-a*h],[b*f-c*e,c*d-a*f,a*e-b*d]]
 const [x,z,o]=columns.map(([u,v,w])=>[(u-.5*w)*ar,v-.5*w,w])
 const u=x[2]*z[2],v=x[2]**2-z[2]**2
 const s=x[0]*z[0]+x[1]*z[1],t=x[0]**2+x[1]**2-z[0]**2-z[1]**2
 const focal=Math.sqrt(-(s*u+t*v)/(u*u+v*v))
 if(!(focal>.22&&focal<6))return null
 const ray=([x,y,z])=>[x/focal,y/focal,z]
 const X=ray(x),Z=ray(z),center=ray(o),k=Math.sign(o[2])/norm(X)
 if(Math.abs(dot(unit(X),unit(Z)))>.04||Math.abs(norm(X)/norm(Z)-1)>.05)return null
 // Camera axes use Y down. Z cross X gives the upward world direction.
 const up=unit(cross(Z,X)),right=mul(X,k),axes=[right,up,unit(cross(right,up))]
 const toRoom=v=>axes.map(axis=>dot(v,axis))
 const toCamera=v=>axes.reduce((p,r,i)=>add(p,mul(r,v[i])),[0,0,0])
 const origin=mul(toRoom(center),-k)
 if(!(origin[1]>.25&&origin[1]<6&&origin.every(finite)))return null
 const cast=p=>({origin,dir:unit(toRoom(ray([(p.x-.5)*ar,p.y-.5,1])))})
 const image=p=>{
  const [x,y,z]=toCamera(sub(p,origin))
  return z>.1?[.5+focal*x/(ar*z),.5+focal*y/z]:null
 }
 // Reject nearly degenerate reconstructions or reflected camera poses.
 for(const [i,[x,z]] of [[0,0],[map.width,0],[map.width,map.depth],[0,map.depth]].entries()){
  const q=image([x,0,z])
  if(!q||dist(q,map.points[i])>.035)return null
 }
 return Object.assign(cast,{origin,toRoom,toCamera,image})
}
function triangulate(a,b){
 if(!a||!b)return null
 const u=a.dir,v=b.dir,w=sub(a.origin,b.origin),cos=dot(u,v)
 if(!finite(cos)||Math.abs(cos)>.93)return null
 const d=(cos*dot(v,w)-dot(u,w))/(1-cos*cos),e=dot(v,w)+d*cos
 if(!(Math.min(d,e)>.2&&Math.max(d,e)<12))return null
 const p=add(a.origin,mul(u,d)),q=add(b.origin,mul(v,e)),residual=norm(sub(p,q))
 return residual<=.075?{p:mean(p,q),error:residual+.006*Math.max(d,e)/Math.sqrt(1-cos*cos)}:null
}
function checkHeight(map,pixel,target){
 const camera=lens(map),fail=reason=>({ok:false,error:null,reason})
 if(map)delete map.heightError
 if(!camera)return fail('Floor only. Use an angled view of the floor for height.')
 if(!Array.isArray(pixel)||pixel.length!==2||!pixel.every(x=>finite(x)&&x>=0&&x<=1)||
   !Array.isArray(target)||target.length!==3||!target.every(finite)||!inside(map,[target[0],target[2]])||
   target[1]<.3||target[1]>3)return fail('Check the raised marker and its height.')
 // Intersect the observed ray with the vertical plane through the known point
 // normal to the horizontal viewing direction. This tests *signed* height.
 const {origin,dir}=camera({x:pixel[0],y:pixel[1]})
 const v=sub(target,origin);v[1]=0
 const d=dot(v,v)/dot(v,dir)
 if(!(d>.2&&d<12))return fail('The raised mark needs a clearer angle.')
 const q=add(origin,mul(dir,d)),error=dist(q,target)
 if(error>.08||q[1]<=0)return {ok:false,error,reason:'Raised marker missed. Recheck height and position.'}
 map.heightError=error
 return {ok:true,error,reason:'Height checked'}
}
const sameRoom=(a,b)=>!!a&&!!b&&['roomId','revision','width','depth'].every(k=>a[k]===b[k])
function readiness(a,b){
 const floor=!!a,depth=!!lens(a),result={floor,depth,body:false,hands:false,reason:'Mark the main floor.'}
 if(!floor)return result
 if(!depth)return {...result,reason:'Floor only. Main camera needs a clearer angle.'}
 if(!b)return {...result,reason:'One camera. Hand distance needs a second angle.'}
 if(!sameRoom(a,b))return {...result,reason:'Mark the same room in both views.'}
 const ca=lens(a),cb=lens(b)
 if(!cb)return {...result,reason:'Floor only. Recheck the second camera angle.'}
 const target=[a.width/2,1.25,a.depth/2]
 const cos=dot(unit(sub(target,ca.origin)),unit(sub(target,cb.origin)))
 if(Math.abs(cos)>.93)return {...result,reason:'Widen the angle between cameras.'}
 if(![a,b].every(m=>finite(m.heightError)&&m.heightError>=0&&m.heightError<=.08))
  return {...result,reason:'Check a raised mark in both cameras.'}
 // Shared calibration contributes once per view, never once per participant.
 const handError=Math.hypot(a.error,b.error,a.heightError,b.heightError)
 const expected=handError+.012*Math.max(dist(ca.origin,target),dist(cb.origin,target))/Math.sqrt(1-cos*cos)
 const body=expected<=.22,hands=expected<=.14
 return {...result,body,hands,handError,reason:hands?'Height checked. Hand distance is an estimate.':'Improve the floor and height marks for hand distance.'}
}

const torso=[11,12,23,24]
function candidates(input,t){
 const {result,aspect,map}=input
 return (result?.landmarks||[]).map((landmarks,i)=>{
  const world=result.worldLandmarks?.[i]
  if(landmarks?.length!==33||world?.length!==33||!torso.every(j=>visible(landmarks[j],.35)&&xyz(world[j]).every(finite)))return null
  const avg=k=>torso.reduce((s,j)=>s+landmarks[j][k]/4,0)
  const size=Math.hypot((landmarks[11].x+landmarks[12].x-landmarks[23].x-landmarks[24].x)*aspect/2,
   (landmarks[11].y+landmarks[12].y-landmarks[23].y-landmarks[24].y)/2)
  if(size<.05||avg('visibility')<.5)return null
  const height=dist(mid(world,11),mid(world,23))
  const shape=[11,23].map(j=>dist(xyz(world[j]),xyz(world[j+1]))/Math.max(.1,height))
  const p={t,aspect,size,x:avg('x'),y:avg('y'),confidence:avg('visibility'),state:'person',landmarks,world,shape}
  p.floor=map;p.support32=ground32(p,map);p.xz=p.support32.position
  return p
 }).filter(Boolean)
}
function predictions(p,q){
 const dt=p.t-q.t,h=Math.min(.25,dt)
 const dx=(p.x-q.x-q.vx*h)*p.aspect,dy=p.y-q.y-q.vy*h
 const travel=Math.hypot(dx,dy),scale=Math.abs(Math.log(p.size/q.size))
 const shape=Math.min(1,dist(p.shape,q.shape))
 const distance=q.xz&&p.xz?dist(p.xz,add(q.xz,mul(q.vel,h))):null
 // Matching features are temporary motion cues. None of them authenticates
 // an account. Floor positions are optional and cannot veto a lone lifted leg.
 const cost=travel+.085*scale+.055*shape+(distance==null?0:Math.min(distance,.7)*.12)
 return {cost,valid:dt>0&&dt<=.4&&travel<.12+.67*dt&&scale<.51&&shape<.8}
}
function separated(pair){
 return Math.abs(pair[0].x-pair[1].x)>=Math.max(.065,.43*(pair[0].size+pair[1].size)/pair[0].aspect)
}
function assess(candidates,prior,reverse){
 const none=[null,null],many=candidates.length===2
 if(!prior){
  if(!many)return {out:none,reason:'Show two people'}
  if(!separated(candidates))return {out:none,reason:'People overlap',tie:true}
  return {out:candidates.slice().sort((a,b)=>reverse?b.x-a.x:a.x-b.x),ok:true}
 }
 if(!candidates.length)return {out:none,reason:'People hidden'}
 const scores=candidates.map(p=>prior.map(q=>predictions(p,q)))
 if(!many){
  const [a,b]=scores[0],i=a.cost<b.cost?0:1
  if(Math.abs(a.cost-b.cost)>.065&&scores[0][i].valid)none[i]=candidates[0]
  return {out:none,reason:'One person hidden'}
 }
 const direct=scores[0][0].cost+scores[1][1].cost,swapped=scores[0][1].cost+scores[1][0].cost
 const i=direct<=swapped?0:1,pair=[candidates[i],candidates[1-i]]
 const overlap=!separated(pair)
 const fail={out:none,reason:overlap?'People overlap':'Identity uncertain',tie:true}
 if(!scores[i][0].valid||!scores[1-i][1].valid||Math.abs(direct-swapped)<.075)return fail
 const dt=Math.max(...pair.map((p,j)=>p.t-prior[j].t))
 const changed=(pair[0].x-pair[1].x)*(prior[0].x-prior[1].x)<=0
 const depth=pair.every((a,i)=>a.xz&&prior[i].xz&&a.support32.state==='both'&&dist(a.xz,prior[i].xz)<.17+2.5*dt)&&
  Math.min(Math.abs(pair[0].xz[1]-pair[1].xz[1]),Math.abs(prior[0].xz[1]-prior[1].xz[1]))>.43&&
  (pair[0].xz[1]-pair[1].xz[1])*(prior[0].xz[1]-prior[1].xz[1])>0
 // On an unmarked single camera only a *continuous*, well separated
 // vertical path with stable, different apparent scales can survive a
 // horizontal crossing. A gap or a near tie must never decide who is A.
 const gap=dt>.26||prior.some(q=>q.hidden)
 const distinct=rows=>Math.abs(Math.log(rows[0].size/rows[1].size))>.24&&Math.abs(rows[0].y-rows[1].y)>.065
 const visual=!gap&&distinct(pair)&&distinct(prior)&&
  (pair[0].y-pair[1].y)*(prior[0].y-prior[1].y)>0&&
  pair.every((p,j)=>Math.abs(Math.log(p.size/prior[j].size))<.15)&&
  prior.every(q=>q.count>=3)
 if((changed||overlap)&&(gap||!depth&&!visual))return fail
 // If both physically feasible paths end in the same two lanes, detector
 // order and stationary velocity cannot prove that nobody crossed between
 // samples. Preserve both hypotheses pending a second view or reconfirmation.
 const spacing=rows=>Math.abs(rows[0].x-rows[1].x)*pair[0].aspect
 const travelLimit=.026+1.36*dt
 const near=Math.max(spacing(pair),spacing(prior))<=travelLimit
 const similar=pair.every((v,k)=>Math.abs(Math.log(v.size/prior[1-k].size))<.22&&
  Math.abs(v.y-prior[1-k].y)<.115&&dist(v.shape,prior[1-k].shape)<.55)
 const possible=pair.every((v,k)=>Math.hypot((v.x-prior[1-k].x)*v.aspect,v.y-prior[1-k].y)<=travelLimit)
 const farOnFloor=pair.every(p=>p.support32.state==="both")&&dist(pair[0].xz,pair[1].xz)>.22+dt*3.8
 if(!farOnFloor&&!gap&&near&&similar&&possible&&!visual&&!depth&&!changed&&!overlap)
  return {out:none,reason:'Possible exchange',alternatives:[pair,[pair[1],pair[0]]]}
 const possibleExchange=Math.abs(prior[0].x-prior[1].x)*pair[0].aspect<.18+1.35*dt
 if(gap&&(possibleExchange||dt>.34))return fail
 return {out:pair,ok:true}
}
function remember(p,prev){
 const dt=p.t-prev?.t
 let vx=0,vy=0,vel=[0,0]
 if(dt>0&&dt<=.28){
  const limit=(v,max)=>Math.min(max,Math.max(-max,v))
  vx=limit(.4*prev.vx+.6*(p.x-prev.x)/dt,1.1)
  vy=limit(.4*prev.vy+.6*(p.y-prev.y)/dt,1.1)
  if(p.xz&&prev.xz)vel=sub(p.xz,prev.xz).map((v,i)=>limit(.4*prev.vel[i]+.6*v/dt,3))
 }
 return {t:p.t,count:dt>0&&dt<.26&&!prev.hidden?prev.count+1:1,x:p.x,y:p.y,xz:p.rawXZ32||p.xz,floor:p.floor,support32:p.support32,size:p.size,vx,vy,vel,aspect:p.aspect,shape:p.shape}
}
// Compare corresponding positions on the floor or, if a foot is hidden,
// independent torso rays. Neither appearance nor detector order can establish
// cross-camera identity. A previously aligned side can cover a short blind spot.
function crossMatch(p,q,cal){
 if(p.length!==2||q.length!==2||!p.every(Boolean)||!q.every(Boolean))return null
 const {ca,cb,margin,ready}=cal
 const costs=p.map(a=>q.map(b=>{
  if(a.support32?.state==='both'&&b.support32?.state==='both'){
   const d=dist(a.xz,b.xz)
   return d+margin<.40?d:Infinity
  }
  if(!ready.body)return Infinity
  const rays=torso.map(i=>triangulate(ca(a.landmarks[i]),cb(b.landmarks[i])))
  if(rays.some(v=>!v||v.p[1]<.12||v.p[1]>2.6))return Infinity
  const size=dist(mean(rays[0].p,rays[1].p),mean(rays[2].p,rays[3].p))
  if(size<.13||size>.95)return Infinity
  return Math.max(...rays.map(v=>v.error))
 }))
 const a=costs[0][0]+costs[1][1],b=costs[1][0]+costs[0][1]
 if(!finite(Math.min(a,b))||Math.abs(a-b)<=2*margin)return null
 return a<b?q:[q[1],q[0]]
}
function calibration(a,b){
 const {time:at,uncertainty:au}=a,{time:bt,uncertainty:bu}=b
 if(!sameRoom(a.map,b.map)||!a.camera||!b.camera||a.camera===b.camera||
   ![a,b].every(v=>v.local===true&&finite(v.time)&&finite(v.uncertainty)&&v.uncertainty>=0&&
    finite(v.aspect)&&Math.abs(v.aspect/v.map.aspect-1)<=.015))return null
 const timeError=Math.abs(at-bt)+au+bu
 if(timeError>.115)return null
 const ca=lens(a.map),cb=lens(b.map)
 if(ca&&cb&&dist(ca.origin,cb.origin)<.24||a.map.points.every((p,i)=>dist(p,b.map.points[i])<.01))return null
 return {ca,cb,timeError,native:a.native!==false&&b.native!==false,ready:readiness(a.map,b.map),margin:.06+Math.hypot(a.map.error,b.map.error)}
}
function pairedRows(p,q,cal){
 const body=cal.ready.body&&cal.timeError<=.06
 const rows=p.map((a,i)=>{
  const b=q[i],x=a.xz,y=b.xz
  const useMain=x&&a.support32.state==='both',useSide=y&&b.support32.state==='both'
  // Two partial views can disagree about the supporting foot. Neither
  // ground point can resolve that disagreement on its own.
  const conflict=x&&y&&!useMain&&!useSide&&a.support32.state!==b.support32.state
  const position=conflict?null:useMain&&useSide?mean(x,y):useMain?x:useSide?y:x||y
  const support=position?(useMain||!useSide&&x?a:b).support32:ground32(null,null)
  return {primary:a,secondary:b,body,support,position,error:cal.margin+(useMain&&useSide?dist(x,y)/2:.14)}
 })
 return Object.assign(rows,{body,timeError:cal.timeError,hands:cal.native&&cal.ready.hands&&cal.timeError<=.06,handError:cal.ready.handError})
}
const measured=(v,i)=>visible(v?.landmarks[i],.5)&&xyz(v.world[i]).every(finite)
// Pose measurements stay relative to this person's own hips. Convert the
// side camera's measured vector into main-camera axes before mixing sources.
function fuseView(a,b,cal,last,source){
 const landmarks=a.landmarks.map(p=>({...p})),world=a.world.map(p=>({...p}))
 const cameras=cal?.ca&&cal.cb&&cal.ready.body&&b
 const ca=cal?.ca,cb=cal?.cb,hip=mid(world,23)
 let anchor=null,ratio=1,valid=false
 if(cameras){
  const pa=dist(hip,mid(world,11)),pb=dist(mid(b.world,23),mid(b.world,11))
  ratio=pa/pb
  const p=[23,24].map(i=>triangulate(ca(a.landmarks[i]),cb(b.landmarks[i])))
  if(p.every(Boolean)&&ratio>.68&&ratio<1.48){
   anchor=mean(p[0].p,p[1].p)
   valid=anchor[1]>.1&&anchor[1]<2
  }
 }
 const joint31=Array.from({length:33},(_,i)=>{
  const main=measured(a,i)
  const evidence={source:main?source:'unknown',age:0}
  if(valid&&measured(b,i)&&i>=11){
   const other=mul(cb.toRoom(sub(xyz(b.world[i]),mid(b.world,23))),ratio)
   const alternate=add(hip,ca.toCamera(other))
   const solution=main?triangulate(ca(a.landmarks[i]),cb(b.landmarks[i])):null
   if(main&&solution&&dist(alternate,xyz(world[i]))<.22&&dist(solution.p,add(anchor,other))<.30){
    evidence.xyz=solution.p;evidence.error=solution.error+cal.ready.handError
    evidence.source='both'
    if(!torso.includes(i)){
     const weight=Math.min(.5,b.landmarks[i].visibility*.55)*(1-cal.timeError/.115)
     const [x,y,z]=add(mul(xyz(world[i]),1-weight),mul(alternate,weight))
     Object.assign(world[i],{x,y,z})
    }
   }else if(!main&&b.landmarks[i].visibility>=.75&&norm(other)<1.6&&cal.timeError<=.06){
    const point=ca.image(add(anchor,other))
    if(point&&point.every(z=>z>=0&&z<=1)){
     const visibility=Math.min(.84,b.landmarks[i].visibility)
     landmarks[i]={...landmarks[i],x:point[0],y:point[1],z:alternate[2],visibility}
     world[i]={x:alternate[0],y:alternate[1],z:alternate[2],visibility}
     evidence.source='side'
    }
   }
  }
  if(evidence.source!=='unknown'){
   last[i]={t:a.t,landmark:landmarks[i],world:world[i],source}
  }else{
   const old=last[i],age=old?a.t-old.t:Infinity
   if(old&&old.source===source&&age>=0&&age<.16-1e-8){
    evidence.source='estimate';evidence.age=age
    landmarks[i]={...old.landmark,visibility:0};world[i]={...old.world,visibility:0}
   }else{
    last[i]=null
    landmarks[i]={x:0,y:0,z:0,visibility:0};world[i]={x:0,y:0,z:0,visibility:0}
   }
  }
  return evidence
 })
 return {...a,landmarks,world,source31:source,joint31}
}
// One resolver for the DDD finger solver and Fitness gestures. A wrist may
// have exactly one current observation. Assignment is independent of CSS,
// handedness labels and the order returned by the detector.
function wrists32(out,detected,aspect){
 const found=detected?.landmarks
 const matches=new Map()
 if(out?.length!==2||!out.every(Boolean)||!Array.isArray(found)||!found.length||found.length>4||!(aspect>0&&finite(aspect)))return []
 const valid=row=>Array.isArray(row)&&row.length===21&&row.every(p=>xyz(p).every(finite))
 for(const [i,hand] of found.entries()){
  const world=detected.worldLandmarks?.[i]
  if(!valid(hand)||(detected.worldLandmarks&&!valid(world)))continue
  const [first,next]=out.flatMap((v,actor)=>[0,1].map(j=>{
   const k=15+j,w=v.landmarks?.[k]
   const present=visible(w,.6)&&(w.presence??1)>.5&&!['unknown','estimate'].includes(v.joint31?.[k]?.source)
   return {actor,j,d:present?Math.hypot((hand[0].x-w.x)*aspect,hand[0].y-w.y):Infinity}
  })).sort((a,b)=>a.d-b.d)
  if(!(first.d<.09&&next.d-first.d>.045))continue
  const key=first.actor*2+first.j
  matches.set(key,matches.has(key)?null:{actor:first.actor,j:first.j,hand,world})
 }
 return [...matches.values()].filter(Boolean)
}
// Transform the trusted side observation into the primary camera's axes.
// This view is for display only. It cannot attest a rep, a transfer, an
// interaction, a learned pose or a new physical identity.
function rescuePose32(v,cal,aspect){
 const {ca,cb}=cal
 if(!cal.ready.body||!v.xz||!ca||!cb)return null
 const hip=mid(v.world,23)
 const offsets=v.world.map(p=>cb.toRoom(sub(xyz(p),hip)))
 const shoes=v.support32.feet.flatMap((p,k)=>p?[mean(offsets[29+k],offsets[31+k])]:[])
 if(!shoes.length)return null
 const ground=shoes.length===2?mean(...shoes):shoes[0]
 const anchor=sub([v.xz[0],0,v.xz[1]],ground)
 if(!anchor.every(finite)||anchor[1]<.1||anchor[1]>2)return null
 const world=offsets.map((d,i)=>{
  const [x,y,z]=ca.toCamera(d)
  return {...v.world[i],x,y,z}
 })
 const landmarks=v.landmarks.map((p,i)=>{
  const pixel=ca.image(add(anchor,offsets[i]))
  if(!pixel||!pixel.every(finite))return {...p,visibility:0}
  return {...p,x:pixel[0],y:pixel[1],z:world[i].z}
 })
 if(!torso.every(j=>visible(landmarks[j],.35)))return null
 const center=k=>torso.reduce((s,j)=>s+landmarks[j][k]/4,0)
 return {...v,aspect,x:center('x'),y:center('y'),world,landmarks,rescue32:true}
}
function tracking31(strict=false){
 let uncertain32,rescueStart
 let epoch=0,swap,mainTracks,sideTracks,pairedFrames,last,reason,seq,source,sideKey,lastMain,lastSide,gap,lostSince,history,lastSource
 function reset(reverse=false){
  uncertain32=rescueStart=null
  epoch++;swap=!!reverse;seq=pairedFrames=0;mainTracks=sideTracks=null;reason=''
  lostSince=null;last=lastMain=lastSide=-Infinity;source=sideKey=lastSource=null;gap=false;history=[[],[]]
 }
 reset()
 function update(a,b=null){
  const t=a?.t
  const wait=(s,lock=true,out=[null,null])=>{
   if(lock&&!reason)reason=s
   if(lock)out=[null,null]
   history=[[],[]]
   return {out,uncertain:true,blocked:!!reason,reason:reason||s,epoch,partial:out.some(Boolean),recovered:false,
    aligned:null,positions:out.map(v=>v?.xz||null)}
  }
  if(reason)return wait(reason)
  if([a,b].some(v=>v?.result?.landmarks?.length>2))return wait('Extra person')
  if(!finite(t)||t<=last||!(a.aspect>0&&finite(a.aspect)))return wait('Stale frame',!!mainTracks)
  if(mainTracks&&(t-last>.65||Math.abs(a.aspect/mainTracks[0].aspect-1)>.015||a.camera!==source))
   return wait('Camera interrupted')
  last=t;source=a.camera
  const p=candidates(a,t)
  let main=assess(p,mainTracks,swap),primary=main.out
  if(main.alternatives&&!uncertain32){
   uncertain32={since:t,paths:main.alternatives.map(row=>row.map((v,i)=>remember(v,mainTracks[i])))}
  }else if(uncertain32){
   // Retain both role histories without allowing either to increment credit.
   // A later low-cost match alone cannot resolve a hidden exchange.
   for(const path of uncertain32.paths){
    const next=assess(p,path,false)
    if(next.ok)next.out.forEach((v,i)=>{path[i]=remember(v,path[i])})
   }
   main={ok:false,out:[null,null],reason:'Possible exchange'};primary=main.out
  }
  let cal=b?calibration(a,b):null,secondary=null,aligned=null,sideOnly=false
  if(cal){
   const key=JSON.stringify([b.camera,a.map.roomId,a.map.revision,b.map.revision,b.map.points])
   if(key!==sideKey){sideKey=key;sideTracks=null;pairedFrames=0;lastSide=-Infinity}
   if(a.time<=lastMain||b.time<=lastSide)cal=null
  }
  if(cal){
   lastMain=a.time;lastSide=b.time
   const q=candidates(b,t),side=sideTracks?assess(q,sideTracks,false):null
   const independent=side?.ok&&pairedFrames>=2
   if(main.ok)secondary=crossMatch(primary,q,cal)
   // Detect conflicting identity assignments, including an exchange hidden
   // between two confident-looking main images.
   if(independent&&secondary&&secondary[0]!==side.out[0])return wait('Views disagree on identity')
   if(independent&&(!main.ok||lastSource==='side'&&!secondary)){
    // Rejoin via physical correspondence to the trusted view rather than
    // sorting the people back into their old lanes.
    const recovered=separatedPair(p)?crossMatch(side.out,p,{...cal,ca:cal.cb,cb:cal.ca}):null
    if(recovered){primary=recovered;secondary=side.out;uncertain32=null}
    else{sideOnly=true;secondary=side.out}
   }
   if(secondary){
    secondary=secondary.map((v,i)=>settle32(v,sideTracks?.[i]))
    if(!sideOnly)primary=primary.map((v,i)=>settle32(v,mainTracks?.[i]))
    if(!sideOnly)aligned=pairedRows(primary,secondary,cal)
    pairedFrames=side?.ok&&side.out[0].landmarks===secondary[0].landmarks?pairedFrames+1:1
    sideTracks=secondary.map((v,i)=>remember(v,sideTracks?.[i]))
   }else if(!side?.ok){
    sideTracks=null;pairedFrames=0
   }
  }
  if(lastSource==='side'&&!secondary){
   gap=true
   return wait('Recheck both camera views',!sideTracks||t-sideTracks[0].t>.25)
  }
  if(uncertain32&&!sideOnly){
   gap=true
   const lock=strict||t-uncertain32.since>=.20
   return {...wait('Possible exchange. Confirm both people',lock),alternatives32:2}
  }
  if(sideOnly){
   rescueStart??=t
   if(t-rescueStart>.60)return wait('Primary view obscured')
   secondary=secondary.map(v=>rescuePose32(v,cal,a.aspect))
   if(!secondary.every(Boolean))return wait('Cannot align the side camera')
  }else{
   rescueStart=null
   if(!aligned)primary=primary.map((v,i)=>settle32(v,mainTracks?.[i]))
  }
  if(!sideOnly&&!primary.every(Boolean)){
   const dt=mainTracks?t-Math.min(...mainTracks.map(v=>v.t)):0
   if(mainTracks)lostSince??=t-dt
   const lock=!!mainTracks&&(strict||main.tie||dt>.30||t-lostSince>.30)
   if(!lock&&mainTracks){
    gap=true
    mainTracks=mainTracks.map((v,i)=>primary[i]?remember(primary[i],v):{...v,hidden:true})
   }
   const partial=wait(main.reason,lock,primary.map((v,i)=>v&&{...v,track:i?'B':'A',epoch,seq:seq+1,source31:'main'}))
   partial.positions=partial.out.map(v=>v?.xz||null)
   partial.support32=partial.out.map(v=>v?.support32||null)
   return partial
  }
  const view=sideOnly?secondary:primary,which=sideOnly?'side':'main'
  const recovered=gap||!!lastSource&&lastSource!==which
  if(recovered)history=[[],[]]
  gap=false;lostSince=null;lastSource=which
  if(!sideOnly)mainTracks=primary.map((v,i)=>remember(v,mainTracks?.[i]))
  seq++
  const out=view.map((v,i)=>{
   const row=strict?v:fuseView(v,aligned?.[i].secondary,cal,history[i],which)
   return {...row,track:i?'B':'A',epoch,seq,v:mainTracks[i].vx}
  })
  const support32=out.map((v,i)=>{
   const m=aligned?.[i]
   if(!m)return v.support32
   const support=m.support
   return {...support,position:m.position,uncertainty:m.position?Math.max(m.error,support.uncertainty):null}
  })
  return {out,support32,rescue32:sideOnly,uncertain:false,blocked:false,reason:'',epoch,partial:false,recovered,aligned,
   positions:support32.map(row=>row.position)}
 }
 return {reset,update}
}
function separatedPair(p){return p.length===2&&separated(p)}
function support32(view,map,previous){
 return ground32(view,map,previous&&{...previous,floor:previous.floor||map,support32:previous.support32||ground32(previous,map)})
}
const api={support32,wrists32,tracker,calibrate,foot,guard,align,project,visible,tracking31,checkHeight,readiness,lens,triangulate}
if(typeof module==='object'&&module.exports)module.exports=api
root.VP3Scene30=api
})(globalThis)
