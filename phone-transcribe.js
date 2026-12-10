'use strict';
(() => {
  const byId=id=>document.getElementById(id);
  const record=byId('record'),stop=byId('stop'),retry=byId('retry'),status=byId('status'),preview=byId('preview');
  const params=new URLSearchParams(location.search);
  const device=params.get('device'),session=Number(params.get('session'));
  const Speech=window.SpeechRecognition || window.webkitSpeechRecognition;
  let selected=null,current=null;
  async function request(action,fields={}){
    const resp=await fetch('api/phone-location-v1.php',{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      signal:AbortSignal.timeout(12000),headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
      body:JSON.stringify({action,device_id:device,session_id:session,...fields})});
    const result=await resp.json();
    if(!resp.ok||!result.ok)throw Object.assign(new Error(result.error||'Unable to save.'),{status:resp.status});
    return result;
  }
  function update(){
    record.disabled=!selected||!Speech||!!current;
    stop.disabled=!current||current.stopped;
  }
  async function prepare(){
    try{
      const data=await request('transcript_list');
      selected=data.sessions.find(row=>row.id===session);
      if(!selected)throw new Error();
      byId('title').textContent=selected.title;
      byId('source').textContent='Microphone · '+data.source;
      status.textContent=Speech?'Ready. Tap Start transcription to use this microphone.':'Live speech recognition is unavailable in this browser.';
    }catch{selected=null;status.textContent='This phone no longer has access to this transcript.';}
    update();
  }
  function finishMic(t,abort=false){
    t.stopped=true;update();
    if(!t.mic){void flush(t);return;}
    try{if(abort)t.mic.abort();else t.mic.stop();}catch{t.mic=null;void flush(t);}
  }
  function fail(t,error){
    if(current!==t)return;
    const denied=[401,403,404,409,419].includes(error.status);
    t.failed=true;finishMic(t,true);
    retry.hidden=denied||!t.take;
    preview.textContent=t.queue.map(row=>row.text).join(' ');
    status.textContent=(denied?'Recording access ended.':'Saving was interrupted.')+(t.queue.length?' Unsaved words are shown below.':'');
    if(denied||!t.take){clearInterval(t.ping);current=null;selected=null;update();}
  }
  async function flush(t){
    if(t.busy||t.failed||!t.take||current!==t)return;
    t.busy=true;
    try{
      while(t.queue.length){
        const row=t.queue[0];
        await request('transcript_append',{take:t.take,...row,start_ms:Math.max(0,row.start_ms-t.handshake),end_ms:Math.max(0,row.end_ms-t.handshake)});
        t.queue.shift();t.saved++;
      }
      if(t.stopped&&!t.mic){
        clearInterval(t.ping);
        await request('transcript_end',{take:t.take});
        if(current!==t)return;
        current=null;preview.textContent='';
        status.textContent=(t.reason||'Stopped.')+' Saved segments: '+t.saved+'.';update();
      }else if(!t.stopped)status.textContent='Recording · '+t.saved+' saved';
    }catch(error){fail(t,error);}
    finally{t.busy=false;}
  }
  function listen(t){
    const mic=new Speech();t.mic=mic;
    mic.lang=selected.language || 'en-US';mic.continuous=true;mic.interimResults=true;
    const seen=new Set();
    const elapsed=()=>Math.max(0,Math.round(performance.now()-t.origin));
    let start=elapsed();
    mic.onspeechstart=()=>{start=elapsed();};
    mic.onresult=event=>{
      if(current!==t||t.failed)return;
      for(let i=event.resultIndex;i<event.results.length;i++){
        const result=event.results[i],text=String(result[0]?.transcript||'').trim();
        if(!text||seen.has(i))continue;
        preview.textContent=text;
        if(result.isFinal){
          seen.add(i);const end=elapsed();
          t.queue.push({key:crypto.randomUUID(),text,start_ms:start,end_ms:end});start=end;void flush(t);
        }
      }
    };
    mic.onerror=event=>{
      if(current!==t||t.stopped||event.error==='no-speech')return;
      t.reason=event.error==='not-allowed'?'Microphone permission was declined.':'Speech recognition was interrupted.';
      finishMic(t,true);
    };
    mic.onend=()=>{
      if(current!==t)return;
      t.mic=null;
      if(!t.stopped&&!document.hidden){
        t.restart=setTimeout(()=>{if(current===t&&!t.stopped)try{listen(t);}catch{t.reason='Speech recognition stopped.';finishMic(t,true);}},100);
      }else{t.stopped=true;update();void flush(t);}
    };
    mic.start();
  }
  record.onclick=async()=>{
    if(!selected||current)return;
    const t={take:null,queue:[],saved:0,origin:performance.now(),stopped:false,mic:null,ping:0};
    current=t;update();preview.textContent='';status.textContent='Starting microphone…';
    try{
      listen(t);
      const result=await request('transcript_begin');
      t.handshake=Math.round(performance.now()-t.origin);
      t.take=result.take;
      if(current!==t)return;
      t.ping=setInterval(async()=>{
        if(current!==t||t.pinging)return;
        t.pinging=true;
        try{await request('transcript_ping',{take:t.take});}
        catch(error){fail(t,error);}
        finally{t.pinging=false;}
      },15000);
      await flush(t);
    }catch(error){fail(t,error);}
  };
  stop.onclick=()=>{if(current)finishMic(current);};
  retry.onclick=()=>{if(current){current.failed=false;retry.hidden=true;status.textContent='Retrying…';void flush(current);}};
  document.addEventListener('visibilitychange',()=>{if(document.hidden&&current)finishMic(current);});
  window.addEventListener('pagehide',()=>{if(current)finishMic(current,true);});
  window.addEventListener('beforeunload',event=>{if(current?.queue.length){event.preventDefault();event.returnValue='';}});
  void prepare();
})();
