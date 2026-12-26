/* Page-local conversation timings. No storage, network, request text or audio. */
(()=>{
  'use strict';
  if(window.VP3ConversationTrace)return;
  const labels={
    'turn.start':'Turn started','mic.speech':'Speech detected','mic.end':'Speech ended','mic.error':'Microphone failed',
    'speech.interim':'Speech preview','speech.final':'Speech recognized','speech.rejected':'Input filtered',
    'speaker.start':'Checking speaker','speaker.match':'Speaker matched','speaker.rejected':'Speaker filtered','speaker.unknown':'No match',
    'barge.attempt':'Interruption heard','barge.accepted':'Interruption accepted','barge.rejected':'Interruption ignored',
    'voice.stop':'Stopped by voice','voice.cancel':'Voice cancelled','voice.dispatch':'Voice submitted','voice.error':'Voice request failed','voice.first':'Voice response',
    'audio.prepare':'Preparing speech','audio.first':'Playback started','audio.end':'Playback ended','audio.error':'Playback failed','audio.fallback':'Playback fallback',
    'chat.submit':'Message submitted','chat.pending':'Pending card shown','route.start':'Selecting route','route.done':'Route selected',
    'route.specialists':'Specialists selected','route.failed':'Routing failed','route.cancelled':'Routing cancelled',
    'request.start':'Request sent','response.headers':'Headers received','token.first':'First text chunk','reply.visible':'Reply attached','reply.frame':'Visible frame opportunity','input.ready':'Composer ready',
    'request.done':'Response received','reply.done':'Reply complete','request.failed':'Request failed','request.cancelled':'Request cancelled',
    'image.submit':'Image requested','image.queued':'Image queued','image.worker':'Image worker','image.progress':'Image progress',
    'image.retry':'Image retry','image.recover':'Image job resumed','image.cancel':'Cancellation requested',
    'image.cancelled':'Image cancelled','image.done':'Image ready','image.failed':'Image failed',
    'server.request':'PHP request','server.session':'Session access','server.history':'Chat history','server.knowledge':'Knowledge retrieval','server.calendar':'Calendar','server.planner':'Tool selection',
    'server.context':'Building context','server.memory':'Memory retrieval','server.route':'Model routing','server.execution':'Execution outcome',
    'server.specialist':'Specialist','server.answer':'Generating answer','server.provider':'AI provider','server.token':'First provider token',
    'server.persist':'Saving response','server.done':'Server complete','server.error':'Server failed'
  };
  const kinds={text:'Chat',voice:'Voice',image:'Image',chat:'Chat',typed:'Chat',barge:'Interruption'};
  const metricCodes={'chat.pending':'Pending','token.first':'First chunk','reply.visible':'Reply attached','reply.frame':'Visible frame opportunity','input.ready':'Composer ready',
    'audio.first':'First audio','image.queued':'Queued','image.done':'Image ready'};
  const maxTurns=50,maxSteps=96;
  let paused=false,serial=0,active=null,version=0,observerTimer=0,identity=null,participant=0;
  const rows=[],listeners=new Set();
  const clock=()=>performance.now();
  const safe=(fn,otherwise)=>function(...args){try{return fn(...args);}catch{return otherwise;}};
  const scope=()=>{
    const cfg=window.STONEFELLOW_CHAT,session=window.STONEFELLOW_CHAT_CONTINUITY_V87||window.STONEFELLOW_CHAT_CONTINUITY;
    if(!cfg||!Number(cfg.userId)||participant>0||window.VP3ParticipantContinuity?.selectedContext?.())return null;
    const chat=Number(session?.conversationId?.()??cfg.conversationId??0);
    if(!Number.isSafeInteger(chat)||chat<0||Number(session?.agentId?.()??cfg.agentId??0)!==Number(cfg.agentId||0))return null;
    const key=[cfg.userId,cfg.agentId||0,cfg.workingAttentionBinding||''].join('/');
    identity??=key;
    if(key!==identity){rows.length=0;active=null;return null;}
    return chat;
  };
  safe(scope)();
  function changed(){
    version++;
    if(!observerTimer&&listeners.size)observerTimer=setTimeout(()=>{
      observerTimer=0;for(const fn of listeners)try{fn();}catch{}
    },80);
  }
  const codeValue=v=>typeof v==='string'&&/^[a-z][a-z0-9_.-]{0,48}$/i.test(v)&&!/(?:sk-|bearer|secret|password|token[=_-]|api[_-]?key)/i.test(v);
  function clean(input={}){
    const out={};
    for(const k of ['reason','engine','stage','status','route','provider','specialist','mode','source','state','kind']){
      if(codeValue(input[k]))out[k]=input[k];
    }
    if(typeof input.model==='string'&&/^[\w][\w.:\/-]{0,75}$/.test(input.model)&&!/(?:sk-|secret|token|bearer|\/\/)/i.test(input.model))out.model=input.model;
    for(const k of ['status','references','progress','retry','queueMs','count','http','confidence','duration_ms','threshold','level','noiseFloor','waitMs','attempt']){
      const n=input[k];if(Number.isFinite(n)&&n>=-1&&n<=86400000)out[k]=Math.round(n*1000)/1000;
    }
    for(const k of ['providerStarted','replayed','saved','selected','noise','streaming','fallback','matched'])
      if(typeof input[k]==='boolean')out[k]=input[k];
    if(typeof input.speaker==='string')out.speaker=input.speaker.replace(/[\u0000-\u001f\u007f]/g,' ').slice(0,72);
    return out;
  }
  function add(row,code,fields,offset){
    const details=clean(fields),at=Math.max(0,Math.round(offset??clock()-row.start));
    const prev=row.events.at(-1);
    if(prev?.code===code&&['speech.interim','image.progress','response.headers','barge.attempt'].includes(code)
       &&JSON.stringify(prev.fields)===JSON.stringify(details)){prev.repeats=(prev.repeats||1)+1;return;}
    const event={code,at,label:labels[code],fields:details};
    if(row.events.length>=maxSteps){
      let i=row.events.findIndex(e=>e.code==='image.progress'||e.code==='speech.interim');
      row.events.splice(i>0?i:1,1);row.trimmed++;
    }
    row.events.push(event);
    if(code.startsWith('image.'))row.kind='image';
    if(code==='request.start'){row.request=at;row.received=false;row.headers=false;}
    if(code==='chat.submit'||code==='voice.dispatch')row.sent=at;
    if(Object.hasOwn(metricCodes,code)&&row.metrics[code]==null)row.metrics[code]=at;
    row.last=Math.max(row.last,at);
    if(code==='server.request')row.serverStart=at;
    if((code==='server.done'||code==='server.error')&&row.serverStart!=null)row.phpMs=at-row.serverStart;
    if(!code.startsWith('server.')&&code!=='reply.frame'&&code!=='input.ready'){
      if(code==='reply.done'&&['Queued','Speaking','Cancelling'].includes(row.state))return changed();
      if(code==='reply.done'&&row.audioPending){row.state='Preparing audio';return changed();}
      if(code==='audio.prepare'||code==='audio.fallback')row.audioPending=true;
      if(code==='audio.end'||code==='audio.error'||code==='audio.first')row.audioPending=false;
      if(code==='route.done'&&details.route==='review')row.state='Complete';
      else if(/\.(error|failed)$/.test(code))row.state='Failed';
      else if(/\.(cancelled|cancel|stop)$/.test(code))row.state=code==='image.cancel'?'Cancelling':'Stopped';
      else if(code.endsWith('.rejected'))row.state='Filtered';
      else if(['reply.done','audio.end','image.done'].includes(code))row.state='Complete';
      else if(code==='audio.first')row.state='Speaking';
      else if(code==='image.queued')row.state='Queued';
      else if(code==='image.progress'&&details.stage==='queued')row.state='Queued';
      else if(code==='mic.end'&&row.state==='Filtered')return changed();
      else if(!['response.headers','request.done','reply.visible','token.first','voice.first'].includes(code)||row.state!=='Speaking')row.state='In progress';
    }
    changed();
  }
  function begin(kind='text'){
    const chat=scope();if(paused||chat===null)return null;
    const row={id:++serial,chat,kind:Object.hasOwn(kinds,kind)?kind:'text',start:clock(),wall:Date.now(),last:0,
      events:[],state:'In progress',trimmed:0,metrics:{}};
    rows.unshift(row);if(rows.length>maxTurns)rows.pop();active=row.id;
    add(row,'turn.start',{},0);return active;
  }
  function current(id){
    if(paused||id===null)return null;
    const chat=scope();if(chat===null)return null;
    const row=rows.find(r=>r.id===(id??active));
    // Only a still-active unsaved turn may follow its first saved conversation.
    if(row&&row.state==='Capture paused')return null;
    if(row&&row.chat===0&&chat>0&&row.id===active)row.chat=chat;
    return row&&row.chat===chat?row:null;
  }
  function emit(code,fields,id){
    if(paused||!Object.hasOwn(labels,code)||code.startsWith('server.'))return;
    let row=current(id);
    if(!row&&id===undefined&&/^(mic|barge|speech|audio|speaker)\./.test(code))row=current(begin('voice'));
    if(row)add(row,code,fields);
  }
  function server(trace,id){
    if(!Array.isArray(trace?.events))return;
    const row=current(id);if(!row||row.received)return;
    const elapsed=Math.max(0,clock()-row.start-(row.request||0));
    row.received=true;
    for(const e of trace.events.slice(0,48)){
      if(!Object.hasOwn(labels,e?.stage)||!e.stage.startsWith('server.')||!Number.isFinite(e.at_ms)||e.at_ms<0)continue;
      const {stage,at_ms,...fields}=e;
      delete fields.speaker;
      if(!(fields.duration_ms>=0&&fields.duration_ms<=elapsed+1000))delete fields.duration_ms;
      add(row,stage,fields,(row.request||0)+Math.min(elapsed,at_ms));
    }
  }
  function headers(response,id){
    const row=current(id);if(!row||!response||row.headers)return;
    row.headers=true;
    add(row,'response.headers',{status:response.status});
  }
  function snapshot(cid){
    const chat=scope();
    if(chat===null||(cid!=null&&Number(cid)!==chat))return {rows:[],enabled:false,version,unavailable:true};
    const now=clock();
    const list=rows.filter(r=>r.chat===chat).map(r=>{
      const events=r.events.map(e=>({...e,fields:{...e.fields}})).sort((a,b)=>a.at-b.at);
      const live=['In progress','Queued','Speaking','Cancelling','Preparing audio'].includes(r.state);
      const elapsed=live?Math.max(r.last,Math.round(now-r.start)):r.last;
      const status=live&&elapsed-r.last>30000?'Waiting':r.state;
      // Count overlapping model/context spans only once. Unknown time can
      // include boot, middleware, application logic or as-yet unmeasured work.
      let covered=0,through=r.serverStart;
      for(const e of events){
        if(!e.code.startsWith('server.')||!e.fields.duration_ms||through==null)continue;
        const end=e.at+e.fields.duration_ms;
        covered+=Math.max(0,end-Math.max(through,e.at));
        through=Math.max(through,end);
      }
      const serverMs=r.phpMs??null;
      const otherMs=serverMs==null?null:Math.max(0,serverMs-covered);
      const longest=events.reduce((best,e)=>(e.fields.duration_ms||0)>(best?.fields.duration_ms||0)?e:best,null);
      const answer=r.metrics['reply.visible'];
      const responseMs=r.request!=null&&answer>=r.request?answer-r.request:null;
      return {id:r.id,time:r.wall,kind:r.kind,label:kinds[r.kind],elapsed,last:r.last,live,status,events,trimmed:r.trimmed,
        longest,responseMs,serverMs,otherMs,
        metrics:Object.entries(r.metrics).map(([key,value])=>({key,label:metricCodes[key],ms:value}))};
    });
    return {rows:list,enabled:!paused,version,maxTurns};
  }
  function describe(fields,display=false){
    return Object.entries(fields).flatMap(([k,v])=>{
      if(k==='speaker')return display?[v]:[];
      if(k==='duration_ms')return [v+' ms'];
      if(k==='confidence')return ['similarity '+v.toFixed(3)];
      if(k==='status'&&typeof v==='number')return ['HTTP '+v];
      if(k==='progress')return [v+'%'];
      if(k==='queueMs')return ['queue '+v+' ms'];
      if(k==='reason'||k==='model'||k==='provider'||k==='engine'||k==='status'||k==='route'||k==='specialist')return [String(v)];
      return [k.replace(/([A-Z])/g,' $1').toLowerCase()+' '+v];
    }).join(' · ');
  }
  const report=cid=>{
    const v=snapshot(cid);if(v.unavailable)return '';
    const lines=['Conversation timeline · '+(paused?'Capture paused':'Capture on')+' · '+v.rows.length+' retained in this Chat',
      'Newest 16 turns · wall time, then milliseconds from turn start. PHP offsets use dispatch as an estimated origin. Frame timing indicates a paint opportunity, not confirmed display. Names and content omitted.'];
    for(const item of v.rows.slice(0,16)){
      lines.push('Turn '+item.id+' · '+new Date(item.time).toISOString()+' · '+item.label+' · '+item.status+' · '+item.elapsed+' ms');
      if(item.responseMs!=null)lines.push('  Dispatch to reply attachment '+item.responseMs+' ms');
      if(item.serverMs!==null)lines.push('  PHP total '+item.serverMs+' ms · outside measured stages '+item.otherMs+' ms');
      if(item.longest)lines.push('  Longest measured server stage · '+item.longest.label+' · '+item.longest.fields.duration_ms+' ms');
      if(item.live)lines.push('  Last event '+(item.elapsed-item.last)+' ms ago');
      if(item.trimmed)lines.push('  '+item.trimmed+' intermediate events omitted');
      for(const e of item.events){
        const meta=describe(e.fields);
        lines.push('  +'+e.at+' ms · '+e.label+' ['+e.code+']'+(meta?' · '+meta:'')+(e.repeats?' ×'+e.repeats:''));
      }
    }
    return lines.join('\n');
  };
  const reset=()=>{rows.length=0;active=null;changed();};
  window.addEventListener('stonefellow:chat-context-changing',()=>{
    active=null;for(let i=rows.length-1;i>=0;i--)if(!rows[i].chat)rows.splice(i,1);
    changed();
  });
  window.addEventListener('vp3:participant-task-context',e=>{participant=Number(e.detail?.participant_id)||0;active=null;changed();});
  window.addEventListener('vp3:participant-selection-changed',()=>{active=null;changed();});
  window.addEventListener('pagehide',reset);
  window.VP3ConversationTrace=Object.freeze({
    begin:safe(begin,null),emit:safe(emit),headers:safe(headers),server:safe(server),
    enabled:safe(()=>!paused&&scope()!==null,false),
    snapshot:safe(snapshot,{rows:[],enabled:false,unavailable:true}),describe:safe(describe,''),
    report:safe(report,''),subscribe:fn=>{listeners.add(fn);return()=>listeners.delete(fn);},
    pause:value=>{
      paused=!!value;active=null;
      if(paused)for(const r of rows)if(['In progress','Queued','Speaking','Cancelling','Preparing audio'].includes(r.state))r.state='Capture paused';
      changed();
    },clear:safe(()=>{const chat=scope();for(let i=rows.length-1;i>=0;i--)if(rows[i].chat===chat)rows.splice(i,1);active=null;changed();})
  });
})();
