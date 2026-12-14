(()=>{
  'use strict';
  const frequencies=['80 Hz','250 Hz','1 kHz','4 kHz','12 kHz'];
  const labels={compression:'Compression',space3:'Vocal space at 1 kHz',space4:'Vocal space at 4 kHz'};
  frequencies.forEach((hz,i)=>labels['eq'+(i+1)]='EQ at '+hz);
  const isVoice=row=>/^vocals?$/i.test(row?.role||'');
  // Whole-source spectra suggest what to audition. Only offer vocal space
  // where the two current clips actually overlap at the marked passage.
  function plan(sources,rows,placements,audible){
    const result=[];
    const voices=sources.filter(s=>isVoice(rows.get(s.key))&&s.peak!==null&&s.peak>=-50&&audible(s.key))
      .map(s=>({s,spans:placements(s.key,{from:0,to:s.duration})}));
    for(const source of sources){
      const {key,events,peak,bands,crest,channels}=source,row=rows.get(key);
      const stem=!!row?.id;
      const seen=new Set();
      function offer(priority,marker,title,reason,strategy='',extra={}){
        result.push({key,priority,marker,title,reason,strategy,...extra});
      }
      for(const [i,e] of events.entries()){
        if(seen.has(e.code))continue;
        seen.add(e.code);
        switch(e.code){
          case 'silent':offer(0,i,'Check the source','No signal was measured. Check the recording before mixing.','',{review:true});break;
          case 'clip':offer(key==='mix'||key==='master'?1:2,i,'Make room for peaks',
            source.fullScale+' full-scale '+(source.fullScale===1?'sample':'samples')+'. Lowering gain can prevent further overload but cannot repair distortion.');break;
          case 'phase':offer(3,i,'Check mono playback','The signal drops by '+Math.abs(e.value)+' dB in mono. Listen before changing stereo effects.','',{review:true});break;
          case 'balance':
            if(channels===2)offer(4,i,'Check stereo placement',Math.abs(e.value)+' dB toward the '+(e.value>0?'left':'right')+'. Check whether this is intentional.','',{review:key==='mix'});
            break;
          case 'peak':if(e.value>-1)offer(5,i,'Leave peak headroom','The highest sample is '+e.value+' dBFS. Compare a short level reduction.');break;
          case 'dc':offer(9,i,'Review possible DC offset','Check the recording chain before adding processing.','',{review:true});break;
          case 'gap':offer(10,i,'Listen for a dropout','Check whether the '+e.value+' s pause belongs in this part.','',{review:true});break;
        }
      }
      if(!stem||peak===null||peak < -50)continue;
      const i=events.findIndex(e=>e.code==='clip'||e.code==='peak');
      if(i<0)continue;
      const band=bands.indexOf(Math.max(...bands));
      if(bands[band]>=45){
        offer(8,i,'Try a gentle EQ cut',bands[band]+'% of measured power is in one band. Compare a cut at '+frequencies[band]+'.','eq'+(band+1));
      }
      if(crest>=12&&peak>=-34&&peak<=0){
        offer(7,i,'Control transient peaks','Peaks sit '+crest+' dB above RMS. Audition light 2:1 compression.','compression');
      }
      if(isVoice(row)||!audible(key)||!voices.length)continue;
      const uses=placements(key,events[i]);
      outer:for(const {s,spans} of voices){
        for(const b of [2,3]){
          if(Math.min(s.bands[b],bands[b])<20)continue;
          const placement=uses.findIndex(use=>spans.some(v=>use.end>v.time&&v.end>use.time));
          if(placement<0)continue;
          offer(6,i,'Make space for vocals','Both this stem and '+rows.get(s.key).name+
            ' have energy near '+frequencies[b]+'. Their clips overlap here. Listen for masking in the mix.',
            'space'+(b+1),{vocal:s.key,placement});
          break outer;
        }
      }
    }
    return result.sort((a,b)=>a.priority-b.priority||a.key.localeCompare(b.key)||a.marker-b.marker);
  }

  function effect(strategy,source,row,stem){
    const compressor=strategy==='compression',band=strategy.at(-1);
    if(!Object.hasOwn(labels,strategy)||!row.id||!stem||stem.plugins.length>=6)
      throw Error('This stem needs a free insert slot. Existing effects were left alone.');
    const plan={stem_id:row.id,insert:true,plugin_index:stem.plugins.length,
      control:compressor?'compressor.threshold':'eq5.b'+band};
    const value=n=>compressor?Math.round((source.peak-n/10)*10)/10:-n/10;
    const describe=n=>compressor?'Threshold '+value(n).toFixed(1)+' dB · 2:1 ratio':
      'Cut '+frequencies[band-1]+' by '+(n/10).toFixed(1)+' dB';
    return {plan,value,describe,min:compressor?10:5,max:compressor?60:30};
  }

  function order(blind,draw=()=>crypto.getRandomValues(new Uint32Array(1))[0]/4294967296){
    const names=['original','standard','personal'];
    if(blind)for(let i=2;i>0;i--){
      const j=Math.floor(draw()*(i+1));
      [names[i],names[j]]=[names[j],names[i]];
    }
    return names;
  }

  function revisionPicker({archive,runs,rows,api,work,add,button,select,stamp,time}){
    if(runs.length<2){add(archive,'p','Save a second inspection to compare revisions.','vi-note');return;}
    const section=add(archive,'details','','vi-plan');
    add(section,'summary','Compare revisions');
    add(section,'p','Choose two inspections of this song. For a mix comparison, save a full mix scan before and after your edits.');
    const list=add(section,'div','','vi-row');
    const first=select(list,'First inspection'),second=select(list,'Second inspection');
    for(const [i,r] of runs.entries()){
      const label='#'+(runs.length-i)+' · '+stamp(r.created_at)+' · '+r.source_count+(Number(r.source_count)===1?' source':' sources')+(Number(r.mix_scan)?' · Mix':Number(r.master_scan)?' · Saved song':' · Stems');
      for(const control of [first,second])control.add(new Option(label,r.run_id));
    }
    first.selectedIndex=1;
    const compare=button(section,'Compare reports',()=>work(async signal=>{
      result.replaceChildren();
      const data=await api('compare_revisions',{first:first.value,second:second.value},signal);
      signal.throwIfAborted();
      add(result,'p','First → second · '+(data.sameMedia?'Same project media revision':'Project media changed')+
        ' · Skipped sources '+data.skipped.join(' → '),'vi-note');
      const names={peak:'Peak · dBFS',lufs:'Loudness · LUFS',fullScale:'Full-scale samples',rightPct:'Right energy · %',
        correlation:'Correlation',crest:'Crest · dB',quietPct:'Quiet · %'};
      if(!data.items.some(item=>item.metrics))
        add(result,'p','No comparable sources. Choose reports with the same source and similar running time.');
      for(const [i,item] of data.items.entries()){
        const card=add(result,'details','','vi-revision');
        add(card,'summary',(rows.get(item.key)?.name||item.key)+' · '+item.state);
        if(!item.metrics){
          add(card,'p',item.durations?'Durations '+item.durations.map(time).join(' → ')+'. Length or channel count changed.':'Missing from one scan. No difference calculated.');
          continue;
        }
        card.open=i===0;
        for(const [key,m] of Object.entries(item.metrics)){
          const line=add(card,'div','','vi-change');
          add(line,'span',names[key]);add(line,'span',(m.from??'—')+' → '+(m.to??'—'));
          const change=m.delta===null?'':(m.delta>0?'+':'')+m.delta+' · ';
          const tag=add(line,'strong',change+m.direction);
          tag.dataset.trend=m.direction;
        }
      }
      add(result,'p','Only fewer full-scale samples and reduced peaks above −1 dBFS count as technical improvements. Listen to judge the mix.','vi-note');
      result.scrollIntoView({block:'nearest'});
    }),'vi-primary');
    const result=add(section,'div');result.setAttribute('aria-live','polite');
    first.onchange=second.onchange=()=>{result.replaceChildren();compare.disabled=first.value===second.value;};
  }

  const api={plan,effect,order,labels,revisionPicker};
  if(typeof module==='object')module.exports=api;
  else window.VP3Adaptive=Object.freeze(api);
})();
