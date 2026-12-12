// Source measurements on decoded 48 kHz PCM. No audio leaves the browser.
'use strict';
const RATE=48000, N=2048;
const db=power=>power>0?10*Math.log10(power):null;
const round=x=>x===null?null:Math.round(x*100)/100;

// K-weighting at 48 kHz, followed by 400 ms blocks at 100 ms intervals.
function loudness(energy){
  const blocks=[];
  for(let i=3;i<energy.length;i++){
    const power=(energy[i]+energy[i-1]+energy[i-2]+energy[i-3])/(RATE*.4);
    if(power>10**((-70+.691)/10))blocks.push(power);
  }
  if(!blocks.length)return null;
  const mean=rows=>rows.reduce((a,b)=>a+b,0)/rows.length;
  const relative=mean(blocks)/10;
  return round(db(mean(blocks.filter(v=>v>relative)))-.691);
}

// Sum windowed spectral energy by channel so opposite phases cannot cancel.
function spectrum(planes){
  const bins=[0,0,0,0,0],re=new Float64Array(N),im=new Float64Array(N);
  const cos=new Float64Array(N),sin=new Float64Array(N);
  for(let i=0;i<N;i++){cos[i]=Math.cos(2*Math.PI*i/N);sin[i]=-Math.sin(2*Math.PI*i/N);}
  for(const samples of planes){
    for(let start=-N/2;start<samples.length;start+=N/2){
      im.fill(0);
      for(let i=0,j=0;i<N;i++){
        re[j]=(samples[start+i]||0)*(.5-.5*cos[i]);
        let bit=N/2;
        while(bit && (j&bit)){j^=bit;bit>>=1;}
        j^=bit;
      }
      for(let half=1;half<N;half*=2){
        const step=N/(2*half);
        for(let i=0;i<N;i+=half*2){
          for(let j=0;j<half;j++){
            const a=i+j,b=a+half,k=j*step;
            const x=re[b]*cos[k]-im[b]*sin[k],y=re[b]*sin[k]+im[b]*cos[k];
            re[b]=re[a]-x;im[b]=im[a]-y;re[a]+=x;im[a]+=y;
          }
        }
      }
      for(let k=1;k<=N/2;k++){
        const hz=k*RATE/N;
        bins[hz<120?0:hz<500?1:hz<2000?2:hz<6000?3:4]+=re[k]*re[k]+im[k]*im[k];
      }
    }
  }
  const sum=bins.reduce((a,b)=>a+b,0);
  return bins.map(x=>sum?round(100*x/sum):0);
}

function analyze(planes){
  const n=planes[0]?.length;
  if(!n||planes.length>2||planes.some(p=>p.length!==n))throw Error('Expected mono or stereo audio.');
  const energy=new Float64Array(Math.floor(n/4800)),windows=new Float64Array(Math.ceil(n/2400));
  let peak=0,peakFrame=0,over=0,first=null;
  const powers=planes.map(samples=>{
    let power=0,x1=0,x2=0,y1=0,y2=0,z1=0,z2=0;
    for(let i=0;i<n;i++){
      const x=samples[i];
      if(!Number.isFinite(x))throw Error('Invalid audio sample.');
      if(Math.abs(x)>peak){peak=Math.abs(x);peakFrame=i;}
      if(Math.abs(x)>=.99995){over++;if(first===null||i<first)first=i;}
      power+=x*x;windows[Math.floor(i/2400)]+=x*x;
      const y=1.53512485958697*x-2.69169618940638*x1+1.19839281085285*x2+1.69065929318241*y1-.73248077421585*y2;
      const z=y-2*y1+y2+1.99004745483398*z1-.99007225036621*z2;
      x2=x1;x1=x;y2=y1;y1=y;z2=z1;z1=z;
      if(i<energy.length*4800)energy[Math.floor(i/4800)]+=z*z;
    }
    return power;
  });
  let quiet=0,run=0,longest=0;
  windows.forEach((power,i)=>{
    const length=Math.min(n-i*2400,2400);
    if(power<1e-6*length*planes.length){quiet+=length;run+=length;longest=Math.max(longest,run);}
    else run=0;
  });
  const sum=powers.reduce((a,b)=>a+b,0);
  return {duration:round(n/RATE),channels:planes.length,peak:round(db(peak*peak)),peakAt:round(peakFrame/RATE),
    lufs:loudness(energy),fullScale:over,firstAt:first===null?null:round(first/RATE),
    quietPct:round(100*quiet/n),longestQuiet:round(longest/RATE),
    rightPct:planes.length===2&&sum?round(100*powers[1]/sum):null,bands:spectrum(planes)};
}
if(typeof module==='object')module.exports=analyze;
else self.onmessage=({data})=>{
  try{self.postMessage({result:analyze(data)});}
  catch(error){self.postMessage({error:error.message});}
};
