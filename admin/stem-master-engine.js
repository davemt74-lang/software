// All processing is local. The worker owns one source and renders alternatives
// serially so a long mix never needs three decoded copies at the same time.
'use strict';
(()=>{
  const native=typeof module==='object';
  if(!native)importScripts('stem-analysis-worker.js');
  const measure=native?require('./stem-analysis-worker.js'):analyze;
  const rate=48000,maxFrames=rate*360,bandNames=['Bass','Low mids','Mids','Presence','Air'];
  const names=['Open','Balanced','Forward'];
  const round=x=>Math.round(x*100)/100, clamp=(x,a,b)=>Math.max(a,Math.min(b,x));
  const gain=db=>Math.pow(10,db/20),level=x=>x>0?round(20*Math.log10(x)):null;
  function stereo(ch){
    if(!Array.isArray(ch)||![1,2].includes(ch.length)||ch.some(x=>!(x instanceof Float32Array)||x.length!==ch[0].length)||
        ch[0].length<19200||ch[0].length>maxFrames)throw Error('Use 0.4 seconds to six minutes of mono or stereo audio.');
    return [ch[0],ch[1]||ch[0]];
  }
  // Hermite interpolation, three intermediate samples. This is deliberately
  // labeled an estimate, not a certified true-peak meter.
  function interPeak(x){
    let max=0;
    for(let i=0;i<x.length;i++){
      const b=x[i],a=i?x[i-1]:0,c=x[i+1]||0,d=x[i+2]||0;
      const u=.5*(c-a),v=a-2.5*b+2*c-.5*d,w=.5*(d-a)+1.5*(b-c);
      max=Math.max(max,Math.abs(b),Math.abs(b+.25*(u+.25*(v+.25*w))),
        Math.abs(b+.5*(u+.5*(v+.5*w))),Math.abs(b+.75*(u+.75*(v+.75*w))));
    }
    return max;
  }
  function stats(input){
    const [l,r]=stereo(input),m=measure([l,r]);
    if(m.lufs===null||!Number.isFinite(m.lufs)||m.peak===null)throw Error('No measurable loudness. Check the source or choose a louder recording.');
    let mid=0,side=0,lr=0,ll=0,rr=0;
    for(let i=0;i<l.length;i++){
      mid+=(l[i]+r[i])**2;side+=(l[i]-r[i])**2;lr+=l[i]*r[i];ll+=l[i]**2;rr+=r[i]**2;
    }
    return {...m,frames:l.length,crest:round(m.peak-10*Math.log10((ll+rr)/(2*l.length))),
      width:round(100*side/(mid+side)),correlation:ll*rr?round(lr/Math.sqrt(ll*rr)):null,
      estimated:level(Math.max(interPeak(l),interPeak(r)))};
  }
  function compare(a,b){
    const rows=[['Loudness','lufs','LUFS'],['Crest factor','crest','dB'],['Side energy','width','%'],['Peak','peak','dBFS']];
    return rows.map(([name,key,unit])=>({name,unit,source:a[key],reference:b[key],delta:round(a[key]-b[key])}))
      .concat(bandNames.map((name,i)=>({name,unit:'%',source:a.bands[i],reference:b.bands[i],delta:round(a.bands[i]-b.bands[i])})));
  }
  function plan(m,ref,profile={},goal='natural'){
    const preserve=goal==='natural',voice=goal==='vocal';
    if(!['natural','vocal','impact'].includes(goal))throw Error('Unknown mastering goal.');
    const eq=bandNames.map((name,i)=>{
      const ratio=ref?10*Math.log10((ref.bands[i]+1)/(m.bands[i]+1)):0;
      const cut=m.bands[i]>55?-.7:0;
      return round(clamp(.26*ratio+cut+(voice&&i===3?.85:0),-2,2));
    });
    const width=round(m.correlation!==null&&m.correlation<.1?.78:ref?clamp(1+(ref.width-m.width)/100,.85,1.12):1);
    const limit=profile.headroom||1.2;
    const target=round(clamp(ref?.lufs??(preserve?-16:voice?-15:-14),-20,-11));
    const suggested=Number.isInteger(profile.preferred)&&profile.preferred>=0&&profile.preferred<3?profile.preferred:1;
    const punch=clamp((m.crest-(ref?.crest??11))/8,-.35,.65);
    const options=names.map((name,i)=>{
      const intensity=[.35,.72,1][i],own=i===suggested;
      return {name,recommended:own,eq:eq.map((x,k)=>round(clamp(x*intensity+(k===3?[0,.25,.75][i]:0)
        +(k===0?[.2,0,-.25][i]:0),-2.5,2.5))),
        width:round(1+(width-1)*intensity),target:round(target+[-1,0,.8][i]),
        ratio:round(clamp(1+([0,.28,.55][i]+(own?(profile.density||0):0))*(1+punch)*(preserve?.55:1),1,preserve?1.4:2)),
        ceiling:-round(clamp(own?limit:1.2,1.1,4))};
    });
    const steps=[];
    if(m.fullScale)steps.push(['Review clipping',m.fullScale+' full-scale samples near '+m.firstAt+' s. Lowering gain cannot undo distortion.']);
    if(m.longestQuiet>=2)steps.push(['Check silence',m.longestQuiet+' s quiet stretch. Check fades and gaps before exporting.']);
    if(m.correlation!==null&&m.correlation<.1)steps.push(['Check mono','Correlation '+m.correlation+'. Narrow the sides and listen for cancellation.']);
    const best=options[suggested];
    steps.push(['Shape the tone',best.eq.map((x,i)=>bandNames[i]+' '+(x>0?'+':'')+x+' dB').join(' · ')],
      ['Protect dynamics','Crest '+m.crest+' dB · linked compression '+best.ratio+':1 · side gain '+best.width+'×'],
      ['Set the output',m.lufs+' LUFS → aim for '+best.target+' LUFS. Estimated peak ceiling '+best.ceiling+' dBTP takes priority.']);
    return {options,steps,suggested,goal};
  }

  // Normalized biquad. Identical coefficients for L/R, independent histories.
  function filter(a,hz,db=0,q=.8,type='bell'){
    const w=2*Math.PI*hz/rate,c=Math.cos(w),s=Math.sin(w)/(2*q),A=10**(db/40);
    let b0=1+s*A,b1=-2*c,b2=1-s*A,a0=1+s/A,a1=-2*c,a2=1-s/A;
    if(type!=='bell'){
      const hp=type==='high';
      b0=b2=(1+(hp?c:-c))/2;b1=(hp?-2:2)*b0;a0=1+s;a2=1-s;
    }
    b0/=a0;b1/=a0;b2/=a0;a1/=a0;a2/=a0;
    let x1=0,x2=0,y1=0,y2=0;
    for(let i=0;i<a.length;i++){
      const x=a[i],y=b0*x+b1*x1+b2*x2-a1*y1-a2*y2;
      a[i]=y;x2=x1;x1=x;y2=y1;y1=y;
    }
  }
  function scale(pair,amount){
    for(const row of pair)for(let i=0;i<row.length;i++)row[i]*=amount;
  }
  function process(input,m,recipe){
    const out=stereo(input).map(x=>x.slice());
    for(const a of out)recipe.eq.forEach((v,i)=>{if(v)filter(a,[80,250,1000,3200,10500][i],v);});
    const [l,r]=out,threshold=gain(m.peak-clamp(m.crest*.7,5,14)),power=1/recipe.ratio-1;
    let env=0;
    const attack=1-Math.exp(-1/(.012*rate)),release=1-Math.exp(-1/(.16*rate));
    for(let i=0;i<l.length;i++){
      const mid=(l[i]+r[i])*.5,side=(l[i]-r[i])*.5*recipe.width;
      const peak=Math.abs(mid)+Math.abs(side);
      env+=(peak-env)*(peak>env?attack:release);
      const k=env>threshold?Math.pow(env/threshold,power):1;
      l[i]=(mid+side)*k;r[i]=(mid-side)*k;
    }
    const pre=stats(out);
    const change=Math.min(12,recipe.target-pre.lufs,recipe.ceiling-pre.estimated-.02);
    scale(out,gain(change));
    return {out,change:round(change)};
  }
  const environments={
    monitors:[],mono:[],phone:[[350,0,.75,'high'],[3100,3,1],[7800,0,.72,'low']],
    car:[[85,4,.9],[340,-2,.7],[11500,0,.7,'low']],
    earbuds:[[55,0,.7,'high'],[140,2,.8],[4200,2.5,1.5]]
  };
  function listen(input,mode,attenuation=0){
    if(!Object.hasOwn(environments,mode))throw Error('Unknown listening environment.');
    const out=stereo(input).map(x=>x.slice());
    if(mode==='mono'||mode==='phone'){
      for(let i=0;i<out[0].length;i++)out[0][i]=out[1][i]=(out[0][i]+out[1][i])/2;
    }
    for(const row of out)for(const args of environments[mode])filter(row,...args);
    const pk=Math.max(...out.map(interPeak));
    scale(out,Math.min(gain(Math.min(0,attenuation)),pk>.999?.999/pk:1));
    return out;
  }
  function encode(input){
    const [l,r]=stereo(input),b=new ArrayBuffer(44+l.length*4),v=new DataView(b);
    for(const [at,s] of [[0,'RIFF'],[8,'WAVEfmt '],[36,'data']])for(let i=0;i<s.length;i++)v.setUint8(at+i,s.charCodeAt(i));
    for(const [p,n] of [[4,b.byteLength-8],[16,16],[24,rate],[28,rate*4],[40,b.byteLength-44]])v.setUint32(p,n,true);
    for(const [p,n] of [[20,1],[22,2],[32,4],[34,16]])v.setUint16(p,n,true);
    for(let i=0;i<l.length;i++){
      v.setInt16(44+4*i,clamp(Math.round(l[i]*32768),-32768,32767),true);
      v.setInt16(46+4*i,clamp(Math.round(r[i]*32768),-32768,32767),true);
    }
    return b;
  }
  function verify(buffer,frames,reuse){
    const view=new DataView(buffer),n=frames*4;
    if(!Number.isInteger(frames)||frames>maxFrames||frames<19200||buffer.byteLength!==44+n||
       view.getUint32(0)!==0x52494646||view.getUint32(4,true)!==n+36||view.getUint32(8)!==0x57415645||
       view.getUint32(12)!==0x666d7420||view.getUint32(16,true)!==16||view.getUint32(20,true)!==131073||
       view.getUint32(24,true)!==rate||view.getUint32(28,true)!==rate*4||view.getUint32(32,true)!==1048580||
       view.getUint32(36)!==0x64617461||view.getUint32(40,true)!==n)throw Error('WAV integrity check failed.');
    const out=reuse||[new Float32Array(frames),new Float32Array(frames)];
    for(let i=0;i<frames;i++){out[0][i]=view.getInt16(44+4*i,true)/32768;out[1][i]=view.getInt16(46+4*i,true)/32768;}
    return stats(out);
  }
  function readiness(m,recipe,original){
    const rows=[];
    const row=(label,value,warn,stop=false)=>rows.push({label,value,state:stop?'stop':warn?'review':'pass'});
    row('WAV integrity',m.frames+' frames · 48 kHz · 16-bit stereo',false);
    row('Full scale',m.fullScale+' samples',false,m.fullScale>0);
    row('Estimated peak',m.estimated+' dBTP · ceiling '+recipe.ceiling,m.estimated>recipe.ceiling,m.estimated>=0);
    row('Loudness',m.lufs+' LUFS · aim '+recipe.target,Math.abs(m.lufs-recipe.target)>1);
    row('Dynamics',m.crest+' dB crest',m.crest<6||m.crest<original.crest-3);
    row('Phase',m.correlation===null?'One active channel':'Correlation '+m.correlation,m.correlation===null||m.correlation<.1);
    row('Silence',m.longestQuiet+' s longest · '+m.quietPct+'%',m.longestQuiet>=2||m.quietPct>20);
    row('Original recording',original.fullScale+' full-scale samples',original.fullScale>0);
    return rows;
  }
  if(native){module.exports={stats,compare,plan,process,listen,encode,verify,readiness,interPeak};return;}
  let song,info,recipe,reference=null;
  self.onmessage=({data:d})=>{
    try{
      if(d.action==='version_stats'){
        const scan=createInspector(d.audio[0].length,d.audio.length);
        for(let i=0;i<d.audio[0].length;i+=240000)scan.push(d.audio.map(ch=>ch.subarray(i,i+240000)));
        const info=scan.finish();
        info.longestQuiet=info.quietMs/1000;
        info.width=stats(d.audio).width;
        info.events=info.events.filter(event=>event.code!=='peak');
        self.postMessage({info});return;
      }
      if(d.action==='reference'){
        reference=d.audio?stats(d.audio):null;self.postMessage({reference});return;
      }
      if(d.action==='plan'){
        if(d.audio){song=stereo(d.audio);info=stats(song);}
        recipe=plan(info,reference,d.profile,d.goal);
        self.postMessage({info,recipe,comparison:reference?compare(info,reference):[]});return;
      }
      const option=recipe.options[d.index];
      if(d.index!==-1&&!option)throw Error('Choose a version.');
      const {out,change}=option?process(song,info,option):{out:song,change:0};
      if(d.action==='play'){
        const from=Math.min(info.frames-19200,Math.max(0,Math.round(d.from*rate)));
        const end=d.full?info.frames:Math.min(info.frames,from+8*rate);
        const section=out.map(x=>x.subarray(from,end));
        const adjust=d.match?-23-(measure(section).lufs??-23):0;
        const buffer=encode(listen(section,d.mode,adjust));
        self.postMessage({buffer,from:from/rate},[buffer]);return;
      }
      if(!option||d.action!=='render')throw Error('Prepare a master first.');
      const buffer=encode(out),report=verify(buffer,info.frames,out);
      const checks=readiness(report,option,info);
      self.postMessage({buffer,change,report,checks},[buffer]);
    }catch(e){self.postMessage({error:e.message||'Unable to process audio.'});}
  };
})();
