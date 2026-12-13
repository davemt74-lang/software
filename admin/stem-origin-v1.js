// Local music-origin screening. See docs/music-listening/STEM-ORIGIN.md.
// The classifier sees frequency statistics only. It never sees artist, filename or tags.
'use strict';
const vp3OriginDetector = (()=>{
  const packed=typeof module==='object'?require('./stem-origin-weights-v1.js'):vp3MusicCoefficients;
  const bytes=Uint8Array.from(atob(packed),c=>c.charCodeAt(0));
  const data=new DataView(bytes.buffer);
  const N=8192,half=N/2,skip=512,bins=half-skip+1;
  if(bytes.length!==(bins+1)*4)throw Error('Missing local model.');
  const weights=Float64Array.from({length:bins+1},(_,i)=>data.getFloat32(i*4,true));
  if(!weights.every(Number.isFinite))throw Error('Invalid local model.');
  const cos=Float64Array.from({length:N},(_,i)=>Math.cos(2*Math.PI*i/N));
  const sin=Float64Array.from({length:N},(_,i)=>-Math.sin(2*Math.PI*i/N));
  const reversed=Uint16Array.from({length:N},(_,i)=>{
    let out=0;
    for(let bit=1;bit<N;bit*=2){out=2*out+(i&1);i>>=1;}
    return out;
  });

  // The existing inspector supplies 48 kHz PCM. Anti-alias before decimating 3:1.
  // Six lobes of Hann-windowed sinc with a 0.99 roll-off.
  const radius=18;
  const kernel=Float64Array.from({length:radius*2+1},(_,i)=>{
    const t=(i-radius)*Math.PI*.99/3;
    return (.99/3)*(t?Math.sin(t)/t:1)*Math.cos(t/12)**2;
  });

  function summary(){
    return {sum:new Float64Array(bins),frames:0,active:0,wide:0,level:0,squared:0};
  }
  function assess(section){
    const {sum,frames,wide,active}=section;
    const skip=reason=>({score:null,reason});
    // Never interpret a classifier intercept as a positive signal. Reject silent,
    // thin and mostly inactive inputs before evaluating the linear model.
    if(!active)return skip('quiet');
    if(active<Math.max(31,frames*.60))return skip('sparse');
    if(wide<frames*.55)return skip('narrow');
    // A sustained test signal or noise bed can also contain regular peaks.
    // Abstain on nearly constant levels (under 0.3 dB standard deviation).
    if(section.squared/active-(section.level/active)**2<.09)return skip('steady');
    let usable=0;
    for(let i=0;i<bins;i++){
      sum[i]/=frames;
      if(sum[i]>-45)usable++;
    }
    if(usable<1200)return skip('narrow');
    // Ten-bin minimum with nearest-edge extension. The even footprint is [-5,+4].
    let scale=0,dot=0;
    for(let i=0;i<bins;i++){
      let floor=sum[i];
      for(let j=Math.max(0,i-5);j<=Math.min(bins-1,i+4);j++)floor=Math.min(floor,sum[j]);
      const peak=Math.min(5,Math.max(0,sum[i]-Math.max(-45,floor)));
      scale=Math.max(scale,peak);
      dot+=weights[1+i]*peak;
    }
    if(scale<.01)return skip('narrow');
    const logit=weights[0]+dot/(scale+1e-6);
    if(!Number.isFinite(logit))throw Error('Invalid spectral reading.');
    // Integer thousandths of sigmoid output, never a percentage of composition.
    return {score:Math.round(1000/(1+Math.exp(-logit))),reason:'ok'};
  }

  function create(frames){
    if(!Number.isSafeInteger(frames)||frames<=0||frames>48000*1200)throw Error('Invalid length.');
    const duration=Math.ceil(frames/48),model='vp3-fp1';
    if(duration<10000)return {push(){},finish:()=>({model,reason:'short',score:null,sections:[]})};
    const count=Math.max(1,Math.floor(duration/15000));
    const bounds=Array.from({length:count+1},(_,i)=>Math.floor(i*duration/count));
    const whole=summary(),parts=Array.from({length:count},()=>summary());
    const ring=new Float32Array(N*2),mask=ring.length-1;
    const re=new Float64Array(N),im=new Float64Array(N);
    const size=Math.ceil(frames/3);
    let seen=0,produced=0,center=0,section=0,finished=false;
    let tail=new Float32Array(radius);

    function analyzeFrame(){
      while(section+1<count&&center>=bounds[section+1]*16)section++;
      const local=parts[section];
      let power=0;
      im.fill(0);
      for(let j=0;j<N;j++){
        const index=center-half+j;
        const sample=ring[(index<0?-index:index>=size?2*size-2-index:index)&mask];
        power+=sample*sample;
        re[reversed[j]]=sample*(.5-.5*cos[j]);
      }
      for(let span=1;span<N;span*=2){
        const step=N/(2*span);
        for(let base=0;base<N;base+=span*2){
          for(let j=0;j<span;j++){
            const a=base+j,b=a+span,k=j*step;
            const x=re[b]*cos[k]-im[b]*sin[k],y=re[b]*sin[k]+im[b]*cos[k];
            re[b]=re[a]-x;im[b]=im[a]-y;re[a]+=x;im[a]+=y;
          }
        }
      }
      let occupied=0;
      for(let i=0;i<bins;i++){
        const k=i+skip;
        const db=10*Math.log10(Math.max(1e-10,Math.min(1e6,re[k]*re[k]+im[k]*im[k])));
        whole.sum[i]+=db;local.sum[i]+=db;
        if(db>-45)occupied++;
      }
      whole.frames++;local.frames++;
      if(power>=N*1e-6){
        whole.active++;local.active++;
        const level=10*Math.log10(power/N);
        whole.level+=level;local.level+=level;
        whole.squared+=level*level;local.squared+=level*level;
        if(occupied>=1200){whole.wide++;local.wide++;}
      }
      center+=half;
    }

    function push(planes){
      const [a,b]=planes;
      if(finished||!a?.length||planes.length>2||(b&&b.length!==a.length)||seen+a.length>frames)
        throw Error('Invalid origin block.');
      const last=seen+a.length===frames;
      const input=new Float32Array(tail.length+a.length+(last?radius:0));
      input.set(tail);
      for(let i=0;i<a.length;i++){
        const x=b?(a[i]+b[i])*.5:a[i];
        if(!Number.isFinite(x))throw Error('Invalid origin sample.');
        input[tail.length+i]=x;
      }
      // Keep just the convolution overlap. No frame is padded at a chunk boundary.
      let pos=0;
      for(;pos+kernel.length<=input.length;pos+=3){
        let x=0;
        for(let j=0;j<kernel.length;j++)x+=input[pos+j]*kernel[j];
        ring[produced++&mask]=x;
        if(produced>center+half)analyzeFrame();
      }
      tail=input.slice(pos);
      seen+=a.length;
    }
    function finish(){
      if(finished||seen!==frames||produced!==size)throw Error('Incomplete origin scan.');
      finished=true;
      while(center<=size)analyzeFrame();
      return {model,...assess(whole),sections:parts.map((p,i)=>({from:bounds[i],to:bounds[i+1],...assess(p)}))};
    }
    return {push,finish};
  }
  return {create};
})();
if(typeof module==='object')module.exports=vp3OriginDetector;
