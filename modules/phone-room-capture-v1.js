// R5 synthetic room acquisition only. The owner display supplies a live scope,
// a reviewed fixture and a capture-only source. No ordinary Phone dependencies.
// A production camera adapter and an authenticated remote path remain disabled.
export function studioRig(width=960,height=720,{crop=[0,0,width,height],rotation=0}={}) {
  return roomFixture.rig(width,height,crop,rotation);
}

export function createRoomCapture(options) {
  return roomFixture.create(options);
}

const roomFixture=(()=>{
  const rigs=new WeakSet();
  let owner=null;
  const retiring=new Set();
  function stopped(track){
    try{track.stop();}catch{/* Require independent confirmation below. */}
    if(track.readyState==='ended')return true;
    retiring.add(track);
    return false;
  }
  function handoffReady(){
    for(const track of retiring)if(track.readyState==='ended')retiring.delete(track);
    return retiring.size===0;
  }
  const int=Number.isSafeInteger;
  const valid=(condition,reason)=>{if(!condition)throw Error(reason);};
  const rect=(r,w,h)=>Array.isArray(r)&&r.length===4&&Array.from(r).every(int)&&
    r[0]>=0&&r[1]>=0&&r[2]>0&&r[3]>0&&r[0]+r[2]<=w&&r[1]+r[3]<=h;

  // The principal point uses pixel centers. The rotated image uses the
  // corresponding rotated camera axes, so both focal lengths stay positive.
  function rig(width,height,crop,rotation){
    valid(int(width)&&int(height)&&width>=240&&width<=960&&width*3===height*4&&
      rect(crop,width,height)&&[0,90,180,270].includes(rotation),'invalid_calibration');
    const [x,y,w,h]=crop;
    let cx=(width-1)/2-x,cy=(height-1)/2-y,cols=w,rows=h;
    for(let i=0;i<rotation;i+=90)[cx,cy,cols,rows]=[rows-1-cy,cx,rows,cols];
    const focal=440*width/960;
    const K=Object.freeze([[focal,0,cx],[0,focal,cy],[0,0,1]].map(Object.freeze));
    const profile=Object.freeze({width,height,crop:Object.freeze([...crop]),rotation,cols,rows,K});
    rigs.add(profile);
    return profile;
  }

  // The trusted fixture registration includes direct and reflected regions.
  // Only whole rectangular exclusion is supported. Exclusion always wins.
  function redact(input,profile){
    const {masks,pixels,registered}=input;
    const {width,height}=profile;
    if(registered!==true||!Array.isArray(masks)||masks.length<2||masks.length>64)return false;
    let direct=false,reflection=false;
    for(const r of masks){
      if(!rect(r,width,height))return false;
      const [x,y,w,h]=r;
      // The two fixture registration strips are mandatory even if the
      // owner has added a larger region. Neither a duplicate nor a narrower
      // mask is sufficient for the other strip.
      if(y===0&&h>=height/30&&w>=width/20){
        direct ||= x===0;
        reflection ||= x+w===width;
      }
      for(let j=y;j<y+h;j++)pixels.fill(0,4*(j*width+x),4*(j*width+x+w));
    }
    return direct&&reflection;
  }

  const dot=(a,b)=>a[0]*b[0]+a[1]*b[1]+a[2]*b[2];
  const norm=a=>Math.sqrt(dot(a,a));

  // Recover the signed camera center from the four visible calibration
  // disks of the square using its planar homography in normalized coordinates.
  // Frame number and a camera's reported coverage polygon provide no position.
  function board(markers,K){
    const pts=[];
    for(const m of markers){
      if(m.n<12||m.border||m.n<(m.maxX-m.minX+1)*(m.maxY-m.minY+1)*.18)return null;
      pts.push([(m.x/m.n-K[0][2])/K[0][0],(m.y/m.n-K[1][2])/K[1][1]]);
    }
    const equations=[];
    for(let i=0;i<4;i++){
      const x=i===0||i===3?-.5:.5,z=i<2?-.5:.5,[u,v]=pts[i];
      equations.push([x,z,1,0,0,0,-x*u,-z*u,u],[0,0,0,x,z,1,-x*v,-z*v,v]);
    }
    for(let i=0;i<8;i++){
      let p=i;
      for(let j=i+1;j<8;j++)if(Math.abs(equations[j][i])>Math.abs(equations[p][i]))p=j;
      const pivot=equations[p][i];
      if(Math.abs(pivot)<1e-9)return null;
      [equations[i],equations[p]]=[equations[p],equations[i]];
      const row=equations[i];
      for(let k=i;k<9;k++)row[k]/=pivot;
      for(let j=0;j<8;j++)if(j!==i){
        const r=equations[j],a=r[i];
        for(let k=i;k<9;k++)r[k]-=row[k]*a;
      }
    }
    const [a,b,c,d,e,f,g,h]=equations.map(row=>row[8]);
    const sx=norm([a,d,g]),sz=norm([b,e,h]),s=(sx+sz)/2;
    if(!(s>.05&&s<2&&Math.abs(g)+Math.abs(h)<1.95&&Math.abs(sx-sz)<.06*s))return null;
    const X=[a/sx,d/sx,g/sx],Z=[b/sz,e/sz,h/sz],t=[-c/s,-f/s,-1/s];
    if(Math.abs(dot(X,Z))>.06)return null;
    const Y=[Z[1]*X[2]-Z[2]*X[1],Z[2]*X[0]-Z[0]*X[2],Z[0]*X[1]-Z[1]*X[0]];
    const center=[dot(X,t),dot(Y,t),dot(Z,t)];
    return center[1]>.1&&center[1]<8&&norm(center)<10?{center,H:[a,b,c,d,e,f,g,h]}:null;
  }

  // A shared color histogram alone cannot establish shared geometry.
  // Compare projected floor samples outside the scale reference. Count
  // only unmasked points with independent matte floor evidence in both views.
  function visibleFloor(p,profile,[a,b,c,d,e,f,g,h]){
    const {width,height,crop:[left,top,w,hgt]}=profile;
    const focal=440*width/960,visible=new Set();
    for(let i=-12;i<=12;i++)for(let j=-12;j<=12;j++){
      const x=i/4,z=j/4,depth=g*x+h*z+1;
      if(depth<=.05||(Math.abs(x)<.6&&Math.abs(z)<.6))continue;
      const u=Math.round(focal*(a*x+b*z+c)/depth+(width-1)/2);
      const v=Math.round(focal*(d*x+e*z+f)/depth+(height-1)/2);
      if(u<left||u>=left+w||v<top||v>=top+hgt)continue;
      const idx=(v*width+u)*4;
      if(p[idx]===196&&p[idx+1]===184&&p[idx+2]===157&&p[idx+3]===255)visible.add((i+12)*25+j+12);
    }
    return visible;
  }

  // Alpha 0 excludes the entire pixel, including gradients against it.
  // Evaluate the crop in source axes. Rotation is a lossless permutation.
  function measure(p,profile,history){
    const {width,height,crop:[x,y,w,h]}=profile;
    const markers=Array.from({length:4},()=>({x:0,y:0,n:0,border:false,minX:width,minY:height,maxX:0,maxY:0}));
    const hist=new Uint32Array(512),features=new Uint32Array(16);
    let sum=0,sq=0,n=0,edges=0,clipped=0;
    const luma=i=>(p[i]*77+p[i+1]*150+p[i+2]*29)/256;
    for(let j=y;j<y+h;j++)for(let k=x;k<x+w;k++){
      const i=4*(j*width+k);
      if(!p[i+3])continue;
      const r=p[i],g=p[i+1],b=p[i+2],v=luma(i);
      sum+=v;sq+=v*v;n++;
      if(v<8||v>249)clipped++;
      hist[((r>>5)<<6)|((g>>5)<<3)|(b>>5)]++;
      if(k>x&&j>y&&p[i-1]&&p[i-width*4+3]){
        const step=Math.abs(v-luma(i-4))+Math.abs(v-luma(i-width*4));
        edges+=step;
        if(step>24)features[Math.floor((k-x)*4/w)+4*Math.floor((j-y)*4/h)]++;
      }
      const id= r===255&&g===0&&b===0?0:r===0&&g===255&&b===0?1:
        r===0&&g===0&&b===255?2:r===255&&g===0&&b===255?3:-1;
      if(id<0)continue;
      const m=markers[id];
      m.x+=k;m.y+=j;m.n++;
      m.minX=Math.min(m.minX,k);m.maxX=Math.max(m.maxX,k);
      m.minY=Math.min(m.minY,j);m.maxY=Math.max(m.maxY,j);
      if(k===x||k===x+w-1||j===y||j===y+h-1||
         !p[i-1]||!p[i+7]||!p[i-width*4+3]||!p[i+width*4+3])m.border=true;
    }
    const brightness=sum/(n||1),contrast=Math.sqrt(Math.max(0,sq/(n||1)-brightness**2));
    const sharpness=edges/(n||1),obstruction=1-(n-clipped)/(w*h);
    const landmarks=features.filter(v=>v>=8).length;
    const quality=brightness>=35&&brightness<=225&&contrast>=16&&sharpness>=.35&&obstruction<=.45&&landmarks>=5;
    const focal=440*width/960;
    const pose=board(markers,[[focal,0,(width-1)/2],[0,focal,(height-1)/2]]);
    const center=pose?.center;
    const visible=center?visibleFloor(p,profile,pose.H):new Set();
    let overlap=null,separationM=null,sharedSamples=null;
    if(center)for(const old of history.values()){
      const distance=norm(old.center.map((x,i)=>x-center[i]));
      separationM=Math.min(separationM??Infinity,distance);
      // Require both a shared visible reference and compatible unmasked appearance.
      let shared=0;
      for(let k=0;k<hist.length;k++)shared+=Math.min(hist[k]/n,old.hist[k]/old.n);
      let count=0;
      for(const id of visible)if(old.visible.has(id))count++;
      const overlapHere=Math.min(shared,count/Math.max(1,Math.min(old.visible.size,visible.size)));
      if(overlap===null||overlapHere>overlap){overlap=overlapHere;sharedSamples=count;}
    }
    const reason=!quality?'poor_image':!center?'floor_unverified':
      separationM!==null&&separationM<.15?'duplicate_view':
      visible.size<12?'weak_coverage':
      overlap!==null&&(overlap<.35||sharedSamples<6)?'insufficient_overlap':null;
    return {quality,floor:!!center,coverage:reason===null,reason,
      metrics:{brightness,contrast,sharpness,obstruction,landmarks,overlap,separationM,visibleSamples:visible.size,sharedSamples},
      info:{center,hist,n,visible}};
  }

  // Only explicit keep requests reach this step. Never encode source pixels.
  function sanitized(p,{width,crop:[x,y,w,h],rotation,cols}){
    const result=new Uint8ClampedArray(w*h*4);
    for(let j=0;j<h;j++)for(let k=0;k<w;k++){
      const idx=4*((y+j)*width+x+k);
      const dst=4*(rotation===0?j*w+k:rotation===90?k*cols+h-1-j:
        rotation===180?(h-1-j)*w+w-1-k:(w-1-k)*cols+j);
      if(p[idx+3]){
        result[dst]=p[idx];result[dst+1]=p[idx+1];result[dst+2]=p[idx+2];
      }
      result[dst+3]=255;
    }
    return result;
  }

  function fixtureStream(video){
    const track={kind:'video',readyState:'live',enabled:true,muted:false,
      getSettings:()=>({width:video.width.exact,height:video.height.exact,deviceId:video.deviceId.exact,
        zoom:1,resizeMode:'none',rotation:0,mirrored:false,facingMode:'environment'}),
      stop:()=>{track.readyState='ended';}};
    return {getTracks:()=>[track]};
  }

  function loaded(signals){
    const limits={frameGapMs:250,scanLatencyMs:500,audioQueueMs:100,storagePressure:.9};
    if(!signals||typeof signals!=='object')return true;
    for(const [key,max] of Object.entries(limits)){
      const value=signals[key]===undefined?0:signals[key];
      if(!Number.isFinite(value)||value<0||value>=max)return true;
    }
    const battery=signals.battery===undefined?1:signals.battery;
    return !Number.isFinite(battery)||battery<=.15||battery>1||signals.busy===true;
  }

  function create({grant,current,rig:profile,load=()=>({}),reset=()=>{},now=Date.now,
                   previous=()=>null,owns=()=>true,getUserMedia=({video})=>fixtureStream(video),
                   page=globalThis.document,clock=()=>performance.now()}){
    const scope=Object.freeze({...grant});
    let state='new',stream=null,source=null,timer,last=-Infinity,start=0,deadline=0,lastClock=0;
    let paused=false,readyAt=Infinity,pending=false;
    const token=Symbol('fixture-capture');
    const history=new Map();
    const events=[];
    function watch(target,event,fn){
      if(target?.addEventListener){
        target.addEventListener(event,fn);
        events.push(()=>target.removeEventListener(event,fn));
      }
    }
    function stop(){
      for(const off of events.splice(0))off();
      const ended=!source||stopped(source);
      source=null;
      stream=null;
      if(!pending&&owner===token)owner=null;
      return ended;
    }
    function close(){
      if(state==='closed')return;
      state='closed';
      clearInterval(timer);
      for(const slot of history.values()){
        if(slot.pixels.byteLength)slot.pixels.fill(0);
        slot.hist.fill(0);slot.center.fill(0);slot.visible.clear();
      }
      history.clear();
      stop();
      reset();
    }
    function validGrant(){
      const t=now(),m=clock(),active=current();
      const validTime=Number.isFinite(m)&&m>=lastClock&&m<deadline&&int(t)&&
        t>=start&&t<scope.expiresAt;
      lastClock=m;
      if(validTime)start=t;
      return state!=='closed'&&validTime&&!page?.hidden&&active&&
        Object.keys(active).length===Object.keys(scope).length&&
        Object.entries(scope).every(([k,v])=>active[k]===v);
    }
    function exclusive(){
      const prior=previous();
      return owner===token&&owns()===true&&(prior===null||prior?.readyState==='ended');
    }
    function sourceReady(){
      if(!exclusive()||!source||source.kind!=='video'||source.readyState!=='live'||
         source.enabled!==true||source.muted!==false)return false;
      const tracks=stream.getTracks();
      if(tracks.length!==1||tracks[0]!==source)return false;
      const s=source.getSettings();
      return s.deviceId===scope.lens&&s.facingMode==='environment'&&s.width===profile.width&&
        s.height===profile.height&&s.resizeMode==='none'&&s.zoom===1&&s.rotation===0&&s.mirrored===false;
    }
    function guard(){
      try{
        if(validGrant()&&(state==='released'||(state==='opening'?exclusive():state==='live'&&sourceReady())))return true;
      }catch{/* Failure to confirm authority stops the session. */}
      close();
      return false;
    }
    function monitor(){
      watch(page,'visibilitychange',guard);
      watch(page,'freeze',close);
      watch(page?.defaultView,'pagehide',close);
    }
    async function open({approved,handoff}={}){
      valid(state==='new','session_consumed');
      try{
        start=now();lastClock=clock();
        deadline=lastClock+(scope.expiresAt-start);
        valid(rigs.has(profile)&&approved===true&&handoff===true&&owner===null&&handoffReady()&&
          scope.purpose==='room-scan'&&scope.route==='fixture'&&scope.retention==='temporary'&&
          scope.lens==='studio-rear'&&int(scope.issuedAt)&&int(scope.expiresAt)&&scope.issuedAt<=start&&
          scope.expiresAt-scope.issuedAt<=300000&&
          ['account','profile','home','device','revision','token'].every(k=>
            typeof scope[k]==='string'&&scope[k].trim()&&scope[k].length<=256),'invalid_request');
        owner=token;
        state='opening';
        valid(guard()&&!loaded(load()),'unavailable');
        monitor();
        timer=setInterval(guard,100);
        timer.unref?.();
        pending=true;
        const response=await getUserMedia({audio:false,video:{deviceId:{exact:scope.lens},facingMode:{exact:'environment'},
          width:{exact:profile.width},height:{exact:profile.height},resizeMode:{exact:'none'},zoom:{exact:1}}});
        const tracks=response.getTracks();
        if(state!=='opening'||tracks.length!==1||tracks[0].kind!=='video'){
          for(const track of tracks)stopped(track);
          throw Error('unqualified_source');
        }
        stream=response;
        source=tracks[0];
        state='live';
        for(const event of ['ended','mute'])watch(source,event,close);
        for(const event of ['addtrack','removetrack','inactive'])watch(stream,event,close);
        valid(guard(),'unqualified_source');
        readyAt=now();
      }catch{
        close();
        throw Error('Room capture unavailable');
      }finally{
        pending=false;
        if(state==='closed'&&owner===token)owner=null;
      }
    }
    function refused(reason){
      return {camera:false,quality:false,floor:false,coverage:false,counts:history.size,
        accepted:false,metrics:null,reason};
    }
    function pressure(){
      if(!loaded(load()))return false;
      paused=true;
      last=now();
      return true;
    }
    function frame(input,{keep=false}={}){
      const p=input?.pixels;
      try{
        if(state!=='live'||!guard())return refused('closed');
        if(!(p instanceof Uint8ClampedArray)||!(p.buffer instanceof ArrayBuffer)||
          p.length!==4*profile.width*profile.height||input.width!==profile.width||
          input.height!==profile.height||!int(input.index)||input.index<0||input.index>=15||
          ('track' in input&&input.track!==source)||('deviceId' in input&&input.deviceId!==scope.lens)||
          ('zoom' in input&&input.zoom!==1)||('mirrored' in input&&input.mirrored!==false)||
          ('rotation' in input&&input.rotation!==0)){
          close();
          return refused('source_changed');
        }
        const t=now();
        if(pressure())return refused('paused');
        if(paused){
          paused=false;
          last=t;
          return refused('awaiting_fresh_frame');
        }
        if(!int(input.at)||input.at>t||input.at<readyAt||t-input.at>=500||
           input.at<=last||input.at<scope.issuedAt)return refused('stale_frame');
        last=input.at;
        if(!redact(input,profile))return refused('mask_unregistered');
        const {info,...report}=measure(p,profile,history);
        if(history.has(input.index)){
          report.coverage=false;
          report.reason='already_captured';
        }
        if(!guard())return refused('closed');
        if(pressure())return refused('paused');
        if(now()-input.at>=500)return refused('stale_frame');
        const result={...report,camera:true,accepted:false,counts:history.size};
        if(keep===true&&report.coverage){
          const pixels=sanitized(p,profile);
          history.set(input.index,{...info,pixels});
          if(!guard())return refused('closed');
          return {...result,accepted:true,counts:history.size,pixels,width:profile.cols,height:profile.rows,K:profile.K};
        }
        return result;
      }catch{
        close();
        return refused('unavailable');
      }finally{
        if(ArrayBuffer.isView(p)&&p.byteLength)new Uint8Array(p.buffer,p.byteOffset,p.byteLength).fill(0);
      }
    }
    function release(){
      if(state!=='live'||!guard())return false;
      state='released';
      if(!stop()){
        close();
        return false;
      }
      monitor();
      return true;
    }
    return Object.freeze({open,frame,release,close,valid:guard});
  }

  return {rig,create};
})();
