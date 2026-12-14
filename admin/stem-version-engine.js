// Milliseconds at the boundary, dB in tenths and pan in percentage points.
// The preview and the native undo group consume the very same compiled lanes.
(()=>{
  'use strict';
  const native=typeof module==='object';
  const E=native?require('./stem-revision-engine.js'):window.VP3RevisionEngine;
  const order=(a,b)=>a.start-b.start||a.end-b.end||a.note.localeCompare(b.note);
  function draft(items,duration,base,revision){
    return items.filter(n=>n.state==='open').sort((a,b)=>a.position_ms-b.position_ms||a.note_id.localeCompare(b.note_id)).map(n=>{
      const time=Number(n.position_ms);
      return {note:n.note_id,version:Number(n.version),...E.centered(time,duration),keep:true,
        aligned:n.media_revision===revision&&n.mix_key===base&&time<duration,moves:[]};
    });
  }
  function region(regions,ms){
    return (regions||[]).filter(r=>r.start*1000<=ms&&r.end*1000>ms)
      .sort((a,b)=>(a.end-a.start)-(b.end-b.start))[0]?.label||'';
  }
  function suggestions(found,state,active,range){
    const out=[];
    const next=(s,control,n)=>[s.id,control,E.suggest(active,s.id,control,n).amount];
    const offer=(name,moves)=>{
      try{for(const [id,k,v] of moves)E.lane(id,state.stems[id],k,v,range);}
      catch{return;}
      out.push({name,moves});
    };
    const vocal=found.find(s=>s.voice),other=found.find(s=>s.competing);
    if(other)offer('Make space for the vocal · overlapping mids',[next(other,'volume',-15)]);
    if(vocal)offer('Bring the lead forward',[next(vocal,'volume',10)]);
    if(vocal&&other)offer('Balance both · lift lead and ease backing',[[vocal.id,'volume',5],[other.id,'volume',-10]]);
    for(const s of found){
      offer('Ease '+s.name,[next(s,'volume',-15)]);
      offer('Lift '+s.name,[next(s,'volume',10)]);
      for(const dir of [-10,10])offer('Pan '+s.name+(dir<0?' left':' right'),[next(s,'pan',dir)]);
    }
    return out;
  }
  // A note may identify a buried lead. Everything else needs an explicit choice.
  function proposal(text,choices){
    if(!/^(?:the )?(?:lead(?: vocal)?|vocals?|voice) (?:is |are )?(?:too quiet|buried|hard to hear|too soft)[.!]?$/i.test((text||'').trim()))return null;
    return choices.find(c=>c.name==='Bring the lead forward')||null;
  }
  function compile(rows,state,duration){
    const live=rows.filter(n=>n.keep).sort(order),byLane=new Map(),groups=[];
    if(!live.length)throw Error('Select at least one change.');
    for(const row of live){
      E.span(row.start,row.end,duration);
      if(!row.aligned||!row.moves.length)throw Error('Confirm each location and choose a move for each included note.');
      let g=groups.at(-1);
      // Merge nearby windows only if all of the edits fit in one eight-second pair.
      if(g&&(row.start<g.end||row.start-g.end<120&&g.end-g.start<400)&&row.end-g.start<=8000)g.end=Math.max(g.end,row.end);
      else{
        if(g&&row.start<g.end)throw Error('Overlapping edits span more than eight seconds. Shorten or separate the selections.');
        groups.push(g={start:row.start,end:row.end,notes:[]});
      }
      g.notes.push(row.note);
      for(const [id,control,amount] of row.moves){
        const stem=state.stems[id];
        if(!stem||!Number.isInteger(id)||!['volume','pan'].includes(control)||!amount)
          throw Error('A selected stem or move is unavailable.');
        const k=id+'/'+control;
        if(!byLane.has(k))byLane.set(k,{id,control,stem,spans:[]});
        const spans=byLane.get(k).spans,last=spans.at(-1);
        if(last&&last.end>row.start){
          if(last.amount!==amount)throw Error('Conflicting '+control+' changes on stem '+id+'. Choose one or separate their times.');
          last.end=Math.max(last.end,row.end);
        }else spans.push({start:row.start,end:row.end,amount});
      }
    }
    const lanes=[];
    for(const {id,control,stem,spans} of byLane.values()){
      let points=stem.automation[control]||[];
      for(const range of spans)points=E.lane(id,{...stem,automation:{[control]:points}},control,range.amount,range).points;
      lanes.push({id,parameter:control,points});
    }
    lanes.sort((a,b)=>a.id-b.id||a.parameter.localeCompare(b.parameter));
    for(let i=0;i<groups.length;i++){
      const g=groups[i],left=i?Math.floor((groups[i-1].end+g.start)/2):0;
      const right=groups[i+1]?Math.floor((g.end+groups[i+1].start)/2):duration;
      const length=Math.min(8000,right-left);
      if(length<400)throw Error('Separate these edits to allow at least 0.4 seconds of playback.');
      const from=Math.max(left,Math.min(right-length,Math.floor((g.start+g.end-length)/2)));
      Object.assign(g,{from,length});
    }
    return {lanes,groups};
  }
  function patched(state,lanes){
    const next=structuredClone(state);
    for(const {id,parameter,points} of lanes)next.stems[id].automation[parameter]=structuredClone(points);
    return next;
  }
  function restore(state,lanes){
    return lanes.map(({id,parameter})=>({id,parameter,points:state.stems[id].automation[parameter]||[]}));
  }
  // Both buffers advance on the same sample clock. Only gains change when switching.
  function player(ctx,pair,ended){
    const start=ctx.currentTime+.04;
    let closed=false;
    const tracks=pair.map(({bytes},index)=>{
      const buffer=ctx.createBuffer(2,bytes.byteLength/4,48000),data=new DataView(bytes);
      for(let c=0;c<2;c++){
        const out=buffer.getChannelData(c);
        for(let i=0;i<out.length;i++)out[i]=data.getInt16(i*4+c*2,true)/32768;
      }
      const src=ctx.createBufferSource(),amp=ctx.createGain();
      src.buffer=buffer;src.connect(amp);amp.connect(ctx.destination);amp.gain.value=index?0:1;
      return {src,amp};
    });
    const stop=()=>{
      if(closed)return;
      closed=true;
      for(const {src,amp} of tracks){src.onended=null;src.stop();src.disconnect();amp.disconnect();}
    };
    tracks[0].src.onended=()=>{stop();ended();};
    tracks.forEach(t=>t.src.start(start));
    return {stop,switchTo(slot,match){
      const at=ctx.currentTime,target=Math.min(...pair.map(r=>r.rms));
      tracks.forEach(({amp},i)=>amp.gain.setValueAtTime(slot===i?(match?Math.min(1,target/(pair[i].rms||1)):1):0,at));
    }};
  }
  const api={draft,region,suggestions,proposal,compile,patched,restore,player};
  if(native)module.exports=api;else window.VP3VersionEngine=Object.freeze(api);
})();
