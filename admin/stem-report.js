(()=>{
  'use strict';
  const stamp=seconds=>seconds?new Date(seconds*1000).toISOString().replace('T',' ').replace('.000Z',' UTC'):'Date unavailable';
  const join=parts=>parts.filter(v=>v!==null&&v!==undefined&&v!=='').join(' · ');
  const metric=(v,u='')=>v==null?'—':String(v)+u;
  const count=(n,one,many=one+'s')=>metric(n)+' '+(n===1?one:many);
  const scopes={inspection:'Inspection summary',production:'Private production record'};
  const paperStyle=`
  @page{margin:14mm}
  #paper{color:#172b37;background:white;font:15px/1.5 system-ui,sans-serif;text-align:left;
    font-variant-numeric:tabular-nums;overflow-wrap:anywhere;max-width:880px;margin:auto;padding:clamp(12px,4vw,42px)}
  #paper *{box-sizing:border-box}
  #paper h1,#paper h2,#paper h3,#paper p{margin:0 0 8px}
  #paper h1,#paper h2,#paper h3{break-after:avoid;line-height:1.18;letter-spacing:-.025em}
  #paper h1{font-size:clamp(26px,5vw,38px);margin-top:22px}
  #paper h2{font-size:24px;border-top:2px solid #142e39;margin-top:28px;padding-top:15px}
  #paper h3{font-size:17px;margin-top:17px}
  #paper small,#paper code{display:block;color:#4b6570;font-size:12px}
  #paper code{font-size:11px;white-space:normal}
  #paper .eyebrow{display:flex;flex-wrap:wrap;gap:5px;justify-content:space-between;border-bottom:3px solid #077269;
    padding:0 0 12px;color:#07665f;text-transform:uppercase;font-size:12px;font-weight:750;letter-spacing:.09em}
  #paper .stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:12px 0;break-inside:avoid}
  #paper .stat{background:#eff6f5;border-radius:7px;padding:10px 12px}
  #paper .stat b{display:block;font-size:19px;color:#085c59}
  #paper .note{padding:9px 14px;border-left:3px solid #0d8278;background:#f2f7f6;margin:10px 0;font-size:13px}
  #paper .warn{border-color:#b65219;background:#fff4e7}
  #paper .wave{display:flex;align-items:center;height:46px;gap:1px;border-block:1px solid #d8e7e7;margin:8px 0;break-inside:avoid}
  #paper .wave i{background:#078075;flex:1;min-height:1px}
  #paper .row{display:grid;grid-template-columns:minmax(145px,28%) minmax(0,1fr);gap:12px;
    border-top:1px solid #dae5e6;padding:8px 0;break-inside:avoid;font-size:13px}
  #paper .row b{display:block;color:#16475a}
  #paper .row p{margin:0}
  #paper footer{border-top:2px solid #077269;margin-top:28px;padding-top:12px;font-size:12px;break-inside:avoid}
  @media screen and (max-width:570px){#paper .stats{grid-template-columns:1fr 1fr}
    #paper .row{grid-template-columns:1fr;gap:3px}}
  @media print{body{margin:0}#paper{font-size:10pt;max-width:none;padding:0;print-color-adjust:exact;-webkit-print-color-adjust:exact}
    #paper h1{font-size:23pt}#paper h2{font-size:16pt}#paper .row{font-size:9pt}
    #paper .stat b{font-size:13pt}#paper .stat{padding:5px 8px}#paper .note{font-size:9pt}
    #paper .wave{height:30px}#paper p{orphans:2;widows:2}}
  `;
  // Text nodes keep titles and recorded evidence out of markup, URLs and CSS.
  function render(data,receipt,ui){
    const {types,kinds,states,time,assessment,reasons,scoreText}=ui;
    const doc=document.implementation.createHTMLDocument('VP3 Studio · '+scopes[data.scope]);
    const el=(parent,tag,text='',cls='')=>{
      const n=doc.createElement(tag);n.textContent=text;if(cls)n.className=cls;parent.append(n);return n;
    };
    const meta=el(doc.head,'meta');meta.charSet='utf-8';doc.head.prepend(meta);
    const policy=el(doc.head,'meta');policy.httpEquiv='Content-Security-Policy';
    policy.content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";
    const viewport=el(doc.head,'meta');viewport.name='viewport';viewport.content='width=device-width, initial-scale=1';
    const style=el(doc.head,'style',paperStyle),paper=el(doc.body,'main');paper.id='paper';
    const heading=(label,level=2)=>el(paper,'h'+level,label);
    const note=(label,warn=false)=>el(paper,'p',label,warn?'note warn':'note');
    const stats=items=>{
      const group=el(paper,'div','','stats');
      for(const [name,value] of items){
        const item=el(group,'div','','stat');el(item,'small',name);el(item,'b',value);
      }
    };
    const row=(title,label,details)=>{
      const box=el(paper,'div','','row');el(box,'span',title);
      const content=el(box,'div');el(content,'b',label);
      if(details)el(content,'p',details);
      return content;
    };
    const interval=e=>time(e.from)+' – '+time(e.to);
    const bar=el(paper,'div','','eyebrow');
    el(bar,'span','VP3 / Studio');el(bar,'span',scopes[data.scope]);
    heading(data.title||'Audio inspection',1);
    el(paper,'p','Inspection saved '+stamp(data.savedAt));
    const markers=data.sources.reduce((n,s)=>n+s.markers.length,0);
    const flags=data.sources.reduce((n,s)=>n+(s.screening?.sections.filter(w=>w.score>=950).length||0),0);
    const checked=data.sources.some(s=>s.screening);
    stats([['Inspected sources',data.sources.length],['Technical markers',markers],['Pattern flags',checked?flags:'Off'],['Skipped sources',data.skipped]]);
    if(data.skipped)note('Some sources were unavailable. This report covers only the sources listed below.',true);
    note('These measurements describe the saved inspection. They cannot establish authorship, rights or AI use. '+(checked?
      'Local pattern scores measure similarity on a 0–100 scale. They are not probabilities of AI use.':'Local AI pattern screening was off.'));
    if(data.production)note('Private record. The timeline covers this project when the record was prepared. Comparisons belong to this inspection only.',true);
    const project=data.production?.atInspection;
    if(project){
      heading('Project at inspection',3);
      el(paper,'p',join([count(project.credits,'credit'),count(project.edits,'edit'),
        count(project.mixes,'saved mix','saved mixes'),count(project.reviews,'completed review')]));
    }
    for(const s of data.sources){
      const m=s.metrics,v=s.savedSource;
      heading(join([s.label,v?.role]));
      el(paper,'small',join([s.kind==='mix'?'Arrangement clock':'Original file clock',m.channels===1?'Mono':'Stereo',v?kinds[v.kind]:null,
        v?.parent?'Take of '+v.parent:null,v?.added?'Added '+stamp(v.added):null,v?.modified?'Updated '+stamp(v.modified):null]));
      if(data.production&&!v)el(paper,'small','No source snapshot was saved with this earlier inspection.');
      const wave=el(paper,'div','','wave');wave.setAttribute('aria-label','Source level overview');wave.setAttribute('role','img');
      for(const level of m.wave)el(wave,'i').style.height=Math.max(1,level)+'%';
      stats([['Duration',time(m.duration)],['Peak · dBFS',metric(m.peak)],['Loudness · LUFS',metric(m.lufs)],['Full-scale samples',m.fullScale]]);
      el(paper,'p',join(['Peak at '+time(m.peakAt),'Quiet '+m.quietPct+'%','Longest quiet span '+time(m.quietMs),
        'Crest '+metric(m.crest,' dB'),m.channels===2?'Correlation '+metric(m.correlation):null,m.channels===2?'Right energy '+metric(m.rightPct,'%'):null]));
      el(paper,'small',join(m.bands.map((v,i)=>['Bass','Low mids','Mids','Presence','Highs'][i]+' '+v+'%')));
      heading('Technical markers',3);
      if(!s.markers.length)el(paper,'p','No technical markers saved for this source.');
      s.markers.forEach((e,i)=>row(interval(e),'#'+(i+1)+' · '+types[e.code][0],types[e.code][2](e.value)));
      if(m.omitted)note(count(m.omitted,'additional marker')+' exceeded the saved limit.',true);
      if(s.screening){
        const o=s.screening,review=assessment({key:s.kind==='stem'?'stem-local':s.kind,origin:o});
        heading('Local pattern screening',3);
        el(paper,'p',join([review.label,o.score==null?reasons[o.reason]:'Score '+scoreText(o.score)+' / 100',o.model]));
        if(s.kind==='stem')note('Single stems are outside the model’s full-song training domain. Interpret these results with extra caution.');
        for(const section of o.sections)row(interval(section),section.score==null?'Inconclusive':
          (section.score>=950?'Flagged · ':'')+scoreText(section.score)+' / 100',reasons[section.reason]);
      }
      if(s.fingerprint)el(paper,'code',(s.kind==='mix'?'Mix settings':'Source file')+' SHA-256 · '+s.fingerprint);
    }
    if(data.production){
      const {decisions,timeline,unavailable,earlierItemsOmitted}=data.production;
      heading('Correction decisions');
      if(!decisions.length)el(paper,'p','No decisions recorded for this inspection.');
      const reading=m=>join([m.peak+' dBFS peak',m.rms+' dB RMS',m.right+'% right',m.full+' full-scale samples']);
      for(const d of decisions){
        const choice={accept:'Accepted',adjust:'Adjusted',reject:'Kept original'}[d.choice];
        const scope={history:'History only',song:'This song',workspace:'Similar sources'}[d.scope];
        const item=row(stamp(d.at),join([d.source,'#'+d.marker,types[d.issue][0],choice]),
          join([interval(d),d.mode,'Suggested '+d.suggested+' → compared '+d.compared+' '+d.unit]));
        el(item,'p',join([scope,d.status,d.paused?'Learning paused':null,'Prior choices used '+d.priorChoices]));
        el(item,'small','A · '+reading(d.before));el(item,'small','B · '+reading(d.after));
        if(d.trial){
          el(item,'p',(d.trial.blind?'Blind':'Labeled')+' comparison · Preferred '+d.trial.winner);
          el(item,'small','Standard · '+reading(d.trial.standard));
          el(item,'small','Personalized · '+reading(d.trial.personal));
        }
        if(d.wavSha256)el(item,'code','WAV copy SHA-256 · '+d.wavSha256);
      }
      heading('Production timeline');
      el(paper,'p','Project records through preparation. Dates reflect activity recorded in VP3. Credit names, prompts and private notes are omitted.');
      if(unavailable.length)note('Unavailable records · '+unavailable.join(', '),true);
      if(earlierItemsOmitted.length)note('Earlier records outside the export limit · '+earlierItemsOmitted.join(', '),true);
      if(!timeline.length)el(paper,'p','No timeline entries available.');
      for(const e of timeline){
        const detail=[e.source,e.role,e.parent?'Take of '+e.parent:null,...(e.sources||[]),...(e.controls||[])];
        if(e.position!=null)detail.push('Playhead '+time(e.position));
        if(e.review)detail.push('Review '+e.review,interval(e),e.variant,e.current?'Same stem revision':'Earlier stem revision',
          states[e.state],e.family,e.concern,e.recipe?'Suggested '+e.recipe:null,e.applied?'Applied '+e.applied:null,e.preference?'Used earlier feedback':null);
        row(stamp(e.at),kinds[e.kind]||'Studio record',join(detail));
      }
    }
    const footer=el(paper,'footer');
    el(footer,'p','VP3 Studio · Report v1 · First prepared '+stamp(receipt.firstPrepared));
    el(footer,'code','Matching JSON SHA-256 · '+receipt.sha256);
    el(footer,'small','Verify the original JSON in Studio. This digest covers the JSON bytes only.');
    return {html:'<!doctype html>\n'+doc.documentElement.outerHTML,style,paper};
  }

  function open(id,stale,ui){
    const {add,button,api,engine}=ui;
    const box=add(document.body,'dialog','','vp3-inspect vi-export');
    box.dataset.localInspection='';box.setAttribute('aria-label','Export report');
    box.onkeydown=e=>e.stopPropagation();
    const head=add(box,'header');add(head,'h2','Export report');
    const urls=[];let pending=null;
    const close=()=>{pending?.abort();clear();box.close();box.remove();};
    const exit=button(head,'Close',close);box.oncancel=e=>{e.preventDefault();close();};
    const controls=add(box,'section');
    controls.hidden=stale;
    if(stale)add(box,'p','Earlier recording revision. You can verify an existing JSON file here. Inspect the current recording to create a new report.');
    add(controls,'p','Export all sources in this saved inspection. Audio, filenames, prompts and credit names stay out of both reports.');
    const group=add(controls,'fieldset');
    add(group,'legend','Choose what to include');
    for(const [scope,label] of Object.entries(scopes)){
      const tile=add(group,'label');
      const radio=add(tile,'input');radio.name='report-scope';radio.type='radio';radio.value=scope;radio.checked=scope==='inspection';
      const copy=add(tile,'span');add(copy,'b',label);
      add(copy,'small',scope==='inspection'?'Measurements, timed markers and saved AI pattern results. No title, source hashes or production history.':
        'Adds song title, source hashes, take links, project timeline, previous Astra activity and correction decisions.');
      radio.onchange=()=>{clear();status.textContent='';};
    }
    const prepare=button(controls,'Prepare report',()=>run(build),'vi-primary');
    add(controls,'p','VP3 records a checksum when you prepare a report. No audio is sent to Astra.','vi-note');
    const verify=add(box,'details');verify.open=stale;
    add(verify,'summary','Verify a JSON copy');
    add(verify,'p','Choose the original JSON for this inspection. Only its checksum goes to VP3. A match confirms the file is unchanged. It cannot prove authorship.','vi-note');
    const input=add(verify,'input');input.type='file';input.accept='.json,application/json';input.setAttribute('aria-label','Verify JSON file');
    const status=add(box,'p','','vi-status');status.setAttribute('role','status');
    const output=add(box,'section');
    function clear(){
      output.replaceChildren();
      for(const url of urls.splice(0))URL.revokeObjectURL(url);
    }
    async function run(fn){
      if(pending)return;
      const control=pending=new AbortController();
      prepare.disabled=group.disabled=input.disabled=true;exit.textContent='Cancel';
      try{await fn(control.signal);}
      catch(e){if(!control.signal.aborted){clear();status.textContent=e.message;}}
      finally{pending=null;prepare.disabled=group.disabled=input.disabled=false;exit.textContent='Close';}
    }
    input.onchange=()=>run(async signal=>{
      const file=input.files[0];input.value='';if(!file)return;
      status.textContent='Checking this copy…';
      if(!/\.json$/i.test(file.name)||file.size>16*1024*1024)throw Error('Choose a VP3 report JSON file up to 16 MiB.');
      const bytes=await file.arrayBuffer();
      if(!new TextDecoder().decode(bytes.slice(0,80)).startsWith('{"schema":"vp3.studio.report.v1"'))
        throw Error('Unrecognized file. Choose the unmodified VP3 JSON download.');
      const sha256=await engine.hex(bytes);signal.throwIfAborted();
      const r=await api('verify_report',{id,sha256},signal);signal.throwIfAborted();
      status.textContent=r.matched?join(['Exact match',scopes[r.scope],'First prepared '+stamp(r.firstPrepared),
        !r.current?'Earlier recording revision':null]):'No match. The file changed or belongs to another inspection.';
    });
    async function build(signal){
      clear();verify.open=false;
      const scope=group.querySelector(':checked').value;
      status.textContent='Preparing the saved inspection…';
      const result=await api('prepare_report',{id,scope},signal);
      const bytes=new TextEncoder().encode(result.document);
      const digest=await engine.hex(bytes);
      signal.throwIfAborted();
      if(digest!==result.sha256)throw Error('The checksum did not match. Prepare the report again.');
      const data=JSON.parse(result.document);
      if(data.schema!=='vp3.studio.report.v1'||data.scope!==scope||!!data.production!==(scope==='production'))
        throw Error('Report type changed. Reload Studio.');
      const {html,style,paper}=render(data,result,ui);
      const stem='VP3-'+scope+'-'+new Date(data.savedAt*1000).toISOString().slice(0,10)+'-'+digest.slice(0,10);
      const actions=add(output,'div','','vi-downloads');
      function download(label,body,type,ext){
        const a=add(actions,'a',label);
        a.download=stem+'.'+ext;
        a.href=URL.createObjectURL(new Blob([body],{type}));urls.push(a.href);
      }
      download('Download HTML',html,'text/html;charset=utf-8','html');
      download('Download JSON',bytes,'application/json','json');
      const print=button(actions,'Print / Save PDF',()=>{
        try{frame.contentWindow.print();}
        catch{status.textContent='Open the downloaded HTML and choose Print in your browser.';}
      });
      print.disabled=true;
      const preview=add(output,'div','','vi-proof');
      preview.attachShadow({mode:'open'}).append(style,paper);
      const frame=add(output,'iframe');frame.title='Print report';frame.tabIndex=-1;
      frame.setAttribute('aria-hidden','true');frame.setAttribute('sandbox','allow-same-origin allow-modals');
      frame.onload=()=>{print.disabled=false;};frame.srcdoc=html;
      status.textContent=scopes[scope]+' ready · '+count(data.sources.length,'source')+' · '+stamp(data.savedAt);
      status.scrollIntoView({block:'start'});
    }
    box.showModal();return close;
  }
  window.VP3StudioReport=Object.freeze({open});
})();
