// Pure passage operations. Times at the UI boundary are integer milliseconds.
(()=>{
  'use strict';
  const clamp=(v,a,b)=>Math.min(b,Math.max(a,v));
  function time(ms){
    const value=Math.max(0,Math.round(ms));
    return Math.floor(value/60000)+':'+String(Math.floor(value/1000)%60).padStart(2,'0')+'.'+String(value%1000).padStart(3,'0');
  }
  function parse(text){
    const m=/^(\d{1,4}):([0-5]?\d)(?:\.(\d{1,3}))?$/.exec(text.trim());
    if(!m)throw Error('Use minutes and seconds, for example 1:18.400.');
    return Number(m[1])*60000+Number(m[2])*1000+Number((m[3]||'').padEnd(3,'0'));
  }
  function draft(message){
    if(/^(?:prepare|build|make|start|open|show)(?: me)?(?: a| my)? (?:mix 2|second mix|mix versions?)(?: from (?:my |the )?(?:open )?(?:mix )?notes)?(?:[.!?]\s*(?:let me hear the changes first[.!?]?)?)?$/i.test(message.trim()))
      return {versions:true,compose:/^(prepare|build|make|start)/i.test(message)};
    if(/^show (?:my )?(?:mix revisions|mix notes|revision list)[.!?]?$/i.test(message))return {};
    const m=/^(?:flag|mark|note) (.{1,400}?) at (\d{1,4}:[0-5]?\d(?:\.\d{1,3})?)[.!?]?$/i.exec(message.trim());
    return m?{body:m[1],ms:parse(m[2])}:null;
  }
  function centered(ms,duration){
    const width=Math.min(3000,duration),start=clamp(ms-1200,0,duration-width);
    return {start,end:start+width};
  }
  function span(start,end,duration){
    if(![start,end,duration].every(Number.isInteger)||start<0||end>duration||end-start<120||end-start>8000||duration<400)
      throw Error('Choose 0.120 to 8 seconds inside an arrangement of at least 0.4 seconds.');
    const length=Math.min(8000,duration),from=clamp(Math.floor((start+end-length)/2),0,duration-length);
    return {start,end,from,length};
  }
  function candidates(rows,mix,readings,{start,end}){
    const solo=Object.values(mix.stems).some(s=>s.solo);
    const list=[];
    for(const row of rows){
      const id=Number(row.id),s=mix.stems[id],meter=readings[id];
      if(!s||s.muted||solo&&!s.solo||mix.groups?.[s.group]?.muted||!(meter?.power>1e-10))continue;
      const clips=s.clips.filter(c=>!c.muted&&1000*c.timelineStart<end&&1000*(c.timelineStart+c.timelineLength)>start);
      if(!clips.length)continue;
      list.push({id,name:row.name,voice:/^vocals?$/i.test(row.role),clips,db:10*Math.log10(meter.power),mid:meter.mid/meter.power});
    }
    const hasVoice=list.some(x=>x.voice&&x.mid>=.12);
    for(const x of list)x.competing=hasVoice&&!x.voice&&x.mid>=.12;
    return list.sort((a,b)=>Number(b.competing)-Number(a.competing)||b.db-a.db);
  }
  function lane(id,stem,control,amount,{start,end}){
    if(!stem||!Number.isInteger(amount)||!amount||!['volume','pan'].includes(control)||Math.abs(amount)>(control==='pan'?50:60)||
       !Number.isInteger(start)||!Number.isInteger(end)||end-start<120||start<0||end-start>8000)
      throw Error('Select a valid passage and a nonzero change.');
    const prior=stem.automation[control]||[];
    if(prior.some((p,i)=>!Number.isFinite(p.t)||!Number.isFinite(p.v)||(i&&p.t<=prior[i-1].t)))
      throw Error('Resolve duplicate automation points before applying.');
    function read(t){
      if(!prior.length)return stem[control];
      const i=prior.findIndex(p=>p.t>=t);
      if(i<0)return prior.at(-1).v;
      if(!i||prior[i].t===t)return prior[i].v;
      const l=prior[i-1],r=prior[i];
      return l.v+(r.v-l.v)*(t-l.t)/(r.t-l.t);
    }
    const times=new Set([...prior.map(p=>p.t),start/1000,(start+60)/1000,(end-60)/1000,end/1000]);
    if(times.size>64)throw Error('This change needs more than 64 automation points. No points were removed.');
    let changed=false;
    const points=[...times].sort((a,b)=>a-b).map(t=>{
      const original=read(t);
      const w=t<=start/1000||t>=end/1000?0:Math.min(1,(t*1000-start)/60,(end-t*1000)/60);
      const v=control==='volume'?original*(1+w*(10**(amount/200)-1)):original+w*amount/100;
      if(!Number.isFinite(v)||(control==='volume'?(v<0||v>1.5):Math.abs(v)>1))
        throw Error('This move exceeds the mixer limits. Try a smaller change.');
      if(Math.abs(v-original)>1e-7)changed=true;
      return {t,v};
    });
    if(!changed)throw Error('This move would not change the selected stem.');
    return {id,parameter:control,points};
  }
  function suggest(active,stem,control,base){
    const match=active.find(a=>a.stem===stem&&a.control===control&&Math.sign(a.amount)===Math.sign(base));
    return {amount:match?match.amount:base,match};
  }
  function capture(buffer,readings){
    const planes=[buffer.getChannelData(0),buffer.getChannelData(1)];
    const data=new Float32Array(buffer.length*2);
    let peak=0,sum=0;
    for(let i=0;i<data.length;i++){
      const sample=planes[i%2][i>>1];
      data[i]=sample;sum+=sample*sample;peak=Math.max(peak,Math.abs(sample));
    }
    return {data,readings,peak:Math.round(peak*1e6),rms:Math.round(Math.sqrt(sum/data.length)*1e6)};
  }
  function pcm(pass,frames,target=0){
    const scale=target&&pass.rms?Math.min(1,target/pass.rms):1;
    if(!pass.peak||pass.peak>=1e6||frames*2>pass.data.length||frames<19200||frames>384000)
      throw Error('This pass is silent, incomplete or overloaded. Check the mix and try again.');
    const out=new DataView(new ArrayBuffer(frames*4));
    for(let i=0;i<frames*2;i++)out.setInt16(i*2,Math.round(pass.data[i]*scale*32767),true);
    return out.buffer;
  }
  function wav(bytes){
    const data=new Uint8Array(44+bytes.byteLength),v=new DataView(data.buffer);
    for(const [index,str] of [[0,'RIFF'],[8,'WAVEfmt '],[36,'data']])for(let i=0;i<str.length;i++)data[index+i]=str.charCodeAt(i);
    v.setUint32(4,bytes.byteLength+36,true);v.setUint32(16,16,true);v.setUint16(20,1,true);
    v.setUint16(22,2,true);v.setUint32(24,48000,true);v.setUint32(28,192000,true);
    v.setUint16(32,4,true);v.setUint16(34,16,true);v.setUint32(40,bytes.byteLength,true);
    data.set(new Uint8Array(bytes),44);
    return data.buffer;
  }
  const api={time,parse,draft,centered,span,candidates,lane,suggest,capture,pcm,wav};
  if(typeof module==='object')module.exports=api;
  else window.VP3RevisionEngine=Object.freeze(api);
})();
