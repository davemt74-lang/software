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
function spectrum(planes,raw=false){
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
  if(raw)return bins;
  const sum=bins.reduce((a,b)=>a+b,0);
  return bins.map(x=>sum?round(100*x/sum):0);
}

function analyze(planes,stream=null){
  const n=planes[0]?.length;
  if(!n||planes.length>2||planes.some(p=>p.length!==n))throw Error('Expected mono or stereo audio.');
  const energy=new Float64Array(Math.floor(n/4800)),windows=new Float64Array(Math.ceil(n/2400));
  let peak=0,peakFrame=0,over=0,first=null;
  const powers=planes.map((samples,channel)=>{
    let power=0;
    let [x1,x2,y1,y2,z1,z2]=stream?.filters[channel]||[0,0,0,0,0,0];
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
    if(stream)stream.filters[channel]=[x1,x2,y1,y2,z1,z2];
    return power;
  });
  if(stream){stream.accept(planes,energy,powers,windows,peak,peakFrame,over);return;}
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

// The inspector accepts contiguous blocks. Only filter state, aggregates and
// small display data survive a block. Session timestamps use the source clock.
function createInspector(frames,channels){
  if(!Number.isInteger(frames)||frames<1||frames>RATE*1200||![1,2].includes(channels))
    throw Error('Expected a complete mono or stereo source up to 20 minutes.');
  const bandPower=[0,0,0,0,0];
  const energy=[],wave=Array(96).fill(0),sums=[0,0],pending=new Map(),events=[];
  const ms=i=>Math.round(i*1000/RATE);
  let cursor=0,maximum=0,peakAt=0,fullScale=0,quiet=0,quietRun=0,longest=0,cross=0,total=0;
  function add(code,start,end,value){
    total++;
    const from=Math.min(Math.ceil(frames/48)-1,ms(start));
    const event={code,from,to:Math.max(from+1,ms(end)),value:round(value)};
    // Preserve at least one marker of every type if a source exceeds the cap.
    if(events.length<80)events.push(event);
    else if(!events.some(e=>e.code===code)){
      const i=events.findLastIndex((e,j)=>events.findIndex(v=>v.code===e.code)<j);
      if(i>=0)events[i]=event;
    }
  }
  function flush(code){
    const span=pending.get(code);
    if(!span)return;
    pending.delete(code);
    const min={clip:0,phase:.3,balance:1,dc:1,gap:.35}[code];
    if(span.end-span.start<min*RATE)return;
    if(code==='gap'&&(span.start===0||span.end===frames)){
      if(span.end-span.start>=2*RATE)add('silence',span.start,span.end,(span.end-span.start)/RATE);
      return;
    }
    add(code,span.start,span.end,code==='gap'?(span.end-span.start)/RATE:span.value);
  }
  function mark(code,start,end,value){
    const old=pending.get(code);
    if(old&&start>old.end+(code==='clip'?RATE/4:0))flush(code);
    const span=pending.get(code);
    if(!span)pending.set(code,{start,end,value});
    else{
      span.end=end;
      if(code==='clip')span.value+=value;
      else if(Math.abs(value)>Math.abs(span.value))span.value=value;
    }
  }
  const state={filters:[],accept(planes,blocks,powers,windows,peak,at,over){
    const [a,b]=planes,n=a.length;
    spectrum(planes,true).forEach((v,i)=>bandPower[i]+=v);
    if(peak>maximum){maximum=peak;peakAt=cursor+at;}
    fullScale+=over;energy.push(...blocks);powers.forEach((x,c)=>sums[c]+=x);
    for(let i=0;i<n;i+=2400){
      const len=Math.min(n-i,2400),start=cursor+i,end=start+len;
      let dot=0,l=0,r=0,dl=0,dr=0,high=0,hits=0,first=-1,last=-1;
      for(let j=i;j<i+len;j++){
        const x=a[j],y=b?b[j]:0;
        dot+=x*y;l+=x*x;r+=y*y;dl+=x;dr+=y;
        const level=Math.max(Math.abs(x),Math.abs(y));
        high=Math.max(high,level);
        if(level>=.99995){if(first===-1)first=j;last=j;hits+=Number(Math.abs(x)>=.99995)+Number(Math.abs(y)>=.99995);}
      }
      cross+=dot;
      const lastBin=Math.ceil(end*wave.length/frames);
      for(let bin=Math.floor(start*wave.length/frames);bin<lastBin;bin++){
        wave[bin]=Math.max(wave[bin],Math.min(100,Math.round(100*Math.sqrt(high))));
      }
      if(hits)mark('clip',cursor+first,cursor+last+1,hits);
      if(windows[i/2400]<1e-6*len*channels){
        quiet+=len;quietRun+=len;longest=Math.max(longest,quietRun);
        mark('gap',start,end,0);continue;
      }
      quietRun=0;
      const offset=Math.max(Math.abs(dl),Math.abs(dr))/len;
      if(offset>.025)mark('dc',start,end,offset*100);
      if(!b)continue;
      const diff=10*Math.log10((l+1e-12)/(r+1e-12));
      if(Math.abs(diff)>12)mark('balance',start,end,Math.max(-120,Math.min(120,diff)));
      // A low correlation alone can be intentional width. Require actual
      // attenuation when the channels are summed to mono as well.
      const corr=dot/Math.sqrt(l*r||1);
      const mono=(l+r+2*dot)/(2*(l+r));
      if(corr<-.6&&mono<.25)mark('phase',start,end,10*Math.log10(Math.max(1e-12,mono)));
    }
    cursor+=n;
  }};
  return {
    push(planes){
      const n=planes[0]?.length;
      if(!n||planes.length!==channels||n>RATE*5||cursor+n>frames||(cursor+n<frames&&n%4800!==0))throw Error('Invalid inspection block.');
      analyze(planes,state);
    },
    finish(){
      if(cursor!==frames)throw Error('Incomplete audio scan.');
      for(const code of pending.keys())flush(code);
      if(!maximum){events.length=0;total=0;add('silent',0,frames,0);}
      else if(!fullScale)add('peak',peakAt,peakAt+1,20*Math.log10(maximum));
      events.sort((a,b)=>a.from-b.from||a.code.localeCompare(b.code));
      const spectrumSum=bandPower.reduce((a,b)=>a+b,0);
      const sum=sums[0]+sums[1],stereo=sums[0]*sums[1];
      return {duration:Math.ceil(frames/48),channels,peak:round(db(maximum*maximum)),peakAt:Math.min(Math.ceil(frames/48)-1,ms(peakAt)),
        lufs:loudness(energy),fullScale,quietPct:round(100*quiet/frames),quietMs:ms(longest),
        rightPct:channels===2&&sum?round(100*sums[1]/sum):null,
        correlation:stereo?round(cross/Math.sqrt(stereo)):null,
        crest:sum?round(db(maximum*maximum*frames*channels/sum)):null,
        bands:bandPower.map(v=>spectrumSum?round(100*v/spectrumSum):0),wave,events,omitted:total-events.length};
    }
  };
}
if(typeof module==='object'){
  module.exports=analyze;
  module.exports.createInspector=createInspector;
}else{
  let inspector=null,detector=null,requested=false;
  self.onmessage=({data})=>{
    try{
      if(!data?.inspect){self.postMessage({result:analyze(data)});return;}
      if(!inspector){
        inspector=createInspector(data.frames,data.planes.length);
        requested=data.origin===true;
        if(requested){
          // Local, fixed scripts only. Ordinary inspection never loads the model.
          try{
            importScripts('stem-origin-weights-v1.js','stem-origin-v1.js');
            detector=vp3OriginDetector.create(data.frames);
          }catch{detector=null;}
        }
      }
      inspector.push(data.planes);
      if(detector){
        try{detector.push(data.planes);}catch{detector=null;}
      }
      if(!data.last){self.postMessage({next:true});return;}
      const result=inspector.finish();
      if(requested){
        try{result.origin=detector?.finish();}catch{detector=null;}
        if(!result.origin)result.origin={model:'vp3-fp1',reason:'unavailable',score:null,sections:[]};
      }
      self.postMessage({result});
    }catch(error){self.postMessage({error:error.message});}
  };
}
