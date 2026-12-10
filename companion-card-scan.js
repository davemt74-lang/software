(() => {
  'use strict';
  const id=k=>document.getElementById(k),root=id('companion-tool'),image=window.VP3CardImage;
  const original=id('original'),outline=id('outline'),status=t=>id('status').textContent=t;
  let corners=[],turns=0,side='front',version=0,matchVersion=0,saving=false,intent=null;
  const eventId=Number(root.dataset.event);
  let draft=null,restoring=false,originalFile=null,pendingSave=null;
  const sides={front:null,back:null};
  const fields=['name','company','email','phone'],handles=[];
  async function request(action,data){
    const r=await fetch('api/companion-tools-v1.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({csrf:root.dataset.csrf,owner:Number(root.dataset.owner),action,...data})});
    const result=await r.json();if(!r.ok||!result.ok)throw Object.assign(Error(result.error||'Request failed. Try again.'),{status:r.status});return result;
  }
  function snapshot(){
    const cards={};
    for(const [key,card] of Object.entries(sides)){
      if(card)cards[key]={file:card.file,jpeg:card.jpeg,corners:card.corners,turns:card.turns,exposure:card.exposure,printed:card.printed,qr:card.qr,useQR:card.useQR};
    }
    return {cards,side,originalFile,corners,turns,exposure:id('exposure').value,cropping:!id('crop').hidden,
      picking:!id('pickPhoto').hidden,values:Object.fromEntries(fields.map(k=>[k,id(k).value])),
      sources:[...fieldSources].map(([k,v])=>[k,v.card===sides.front?'front':'back',v.value]),note:id('eventNote').value,pendingSave};
  }
  function checkpoint(){
    if(!draft||restoring||(!originalFile&&!sides.front&&!sides.back))return;
    draft.write(snapshot()).catch(()=>status('This browser could not keep the unfinished card. Save it before closing the scanner.'));
  }
  async function drawFile(file,canvas){
    const blob=file instanceof Blob?file:new Blob([file.bytes],{type:file.type});
    const url=URL.createObjectURL(blob);
    try{
      const pic=new Image();pic.src=url;await pic.decode();
      const scale=Math.min(1,1800/Math.max(pic.naturalWidth,pic.naturalHeight));
      canvas.width=Math.round(pic.naturalWidth*scale);canvas.height=Math.round(pic.naturalHeight*scale);
      canvas.getContext('2d').drawImage(pic,0,0,canvas.width,canvas.height);
    }finally{URL.revokeObjectURL(url);}
  }
  function clearMatch(){matchVersion++;id('match').replaceChildren();intent=null;}
  const fieldSources = new Map();
  function choose(field, value, card){
    id(field).value=value;
    fieldSources.set(field,{card,value});
  }
  function discardSide(which){
    const card=sides[which];
    if(!card)return;
    card.stopDecode?.();
    sides[which]=null;
    for(const [field,source] of fieldSources){
      if(source.card!==card)continue;
      fieldSources.delete(field);
      if(id(field).value!==source.value)continue;
      const remaining=choicesFor(field).find(choice=>choice.value.toLowerCase()===source.value.toLowerCase());
      if(remaining)choose(field,remaining.value,remaining.card);
      else id(field).value='';
    }
  }
  function choicesFor(field){
    const options=[];
    function add(value,label,card){
      if(value && !options.some(option=>option.value.toLowerCase()===value.toLowerCase())){
        options.push({value,label,card});
      }
    }
    for(const [which,card] of Object.entries(sides)){
      if(card?.useQR)for(const value of card.qr?.fields?.[field]||[])add(value,which+' QR',card);
    }
    for(const [which,card] of Object.entries(sides))add(card?.printed?.[field]?.trim(),which,card);
    return options;
  }
  function showChoices(fillBlanks=false){
    id('alternatives').replaceChildren();
    for(const field of fields){
      const choices=choicesFor(field);
      if(fillBlanks && !id(field).value && choices.length)choose(field,choices[0].value,choices[0].card);
      for(const {value,label,card} of choices){
        if(value.toLowerCase()===id(field).value.trim().toLowerCase())continue;
        const button=document.createElement('button');button.type='button';
        button.textContent='Use '+field+' from '+label+': '+value;
        button.onclick=()=>{choose(field,value,card);clearMatch();showChoices();};
        id('alternatives').append(button);
      }
    }
  }
  function renderQR(){
    const panel=id('qrReview');panel.replaceChildren();
    for(const [which,card] of Object.entries(sides)){
      if(!card||card.qr?.kind==='none')continue;
      const row=document.createElement('div'),label=document.createElement('p');
      row.append(label);panel.append(row);
      if(!card.qr){label.textContent='Checking the '+which+' for a contact QR code…';continue;}
      if(card.qr.kind!=='contact'){
        label.textContent=card.qr.kind==='error'?'QR reading is unavailable. You can still read the printed details.':
          'The QR code on the '+which+' has no importable contact details.';
        continue;
      }
      label.textContent=(which==='front'?'Front':'Back')+' QR · '+Object.values(card.qr.fields).flat().join(' · ');
      if(card.useQR)continue;
      const use=document.createElement('button');use.type='button';use.textContent='Use QR details from '+which;
      use.onclick=()=>{
        if(saving||sides[which]!==card)return;
        card.useQR=true;clearMatch();showChoices(true);renderQR();
        status('Review the QR details before saving.');
      };
      row.append(use);
    }
  }
  function decodeQR(canvas,card,which){
    let worker,timer,done;
    card.decoded=new Promise(resolve=>{done=resolve;});
    function stop(){clearTimeout(timer);worker?.terminate();card.stopDecode=null;done();}
    function finish(result){
      stop();if(sides[which]!==card)return;
      card.qr=result;renderQR();checkpoint();
    }
    try{
      worker=new Worker(id('qrReview').dataset.worker);card.stopDecode=stop;
      worker.onmessage=event=>finish(event.data);
      worker.onerror=()=>finish({kind:'error'});
      timer=setTimeout(()=>finish({kind:'error'}),12000);
      const pixels=canvas.getContext('2d').getImageData(0,0,canvas.width,canvas.height);
      worker.postMessage(pixels,[pixels.data.buffer]);
    }catch{finish({kind:'error'});}
  }
  function drawHandles(){handles.forEach((h,i)=>{h.style.left=corners[i][0]*100+'%';h.style.top=corners[i][1]*100+'%';});}
  ['Top left','Top right','Bottom right','Bottom left'].forEach((label,i)=>{
    const b=document.createElement('button');b.type='button';b.textContent=String(i+1);b.setAttribute('aria-label',label+' corner');outline.append(b);handles.push(b);
    function move(x,y){
      const next=corners.map(p=>p.slice());next[i]=[x,y].map(n=>Math.max(0,Math.min(1,n)));
      if(image.valid(next)){corners=next;drawHandles();}
    }
    b.onpointerdown=e=>{b.setPointerCapture(e.pointerId);e.preventDefault();};
    b.onpointermove=e=>{if(!b.hasPointerCapture(e.pointerId))return;const r=original.getBoundingClientRect();move((e.clientX-r.left)/r.width,(e.clientY-r.top)/r.height);};
    b.onkeydown=e=>{const d={ArrowLeft:[-.005,0],ArrowRight:[.005,0],ArrowUp:[0,-.005],ArrowDown:[0,.005]}[e.key];if(d){e.preventDefault();move(corners[i][0]+d[0],corners[i][1]+d[1]);}};
  });
  function showPicker(choosingBack=false){
    id('sideLabel').hidden=!choosingBack;
    id('sideLabel').textContent=choosingBack?'Take or choose a photo of the back.':'';
    id('cancelBack').hidden=!choosingBack;
    id('pickPhoto').hidden=false;
  }
  function showPreview(){
    id('crop').hidden=true;
    id('reviewed').hidden=false;
    id('pickPhoto').hidden=true;
    id('sideLabel').hidden=true;
    id('corrected').src=sides.front.jpeg;
    id('backPreview').hidden=id('adjustBack').hidden=id('removeBack').hidden=!sides.back;
    id('scanBack').hidden=Boolean(sides.back);
    if(sides.back)id('correctedBack').src=sides.back.jpeg;
    else id('correctedBack').removeAttribute('src');
    renderQR();showChoices();
  }
  function edit(which){
    const saved=sides[which];
    side=which;++version;clearMatch();id('alternatives').replaceChildren();
    id('reviewed').hidden=true;showPicker(which==='back');
    id('crop').hidden=!saved;
    if(!saved){status('');return;}
    originalFile=saved.file;
    original.width=saved.canvas.width;original.height=saved.canvas.height;
    original.getContext('2d').drawImage(saved.canvas,0,0);
    corners=saved.corners.map(p=>p.slice());turns=saved.turns;id('exposure').value=saved.exposure;drawHandles();
  }
  async function load(file){
    if(file)id('scan-meeting-note').replaceChildren();
    if(!file||saving)return;
    const ticket=++version;clearMatch();id('crop').hidden=true;
    try{
      if(file.size>30*1024*1024)throw Error('Choose a photo under 30 MB.');
      const next=document.createElement('canvas');await drawFile(file,next);if(ticket!==version)return;
      // WebKit ephemeral sessions cannot store File objects in IndexedDB. Keep the bytes and MIME type.
      const source=eventId?{type:file.type,bytes:await file.arrayBuffer()}:file;
      if(ticket!==version)return;
      originalFile=source;if(eventId)id('discardEventCard').hidden=false;original.width=next.width;original.height=next.height;
      original.getContext('2d').drawImage(next,0,0);
      corners=image.detect(original);turns=0;id('exposure').value=0;drawHandles();id('crop').hidden=false;status('');
    }catch(e){if(ticket===version)status('Could not open the photo. Choose a JPEG, PNG, or another image this browser can display.');}
    finally{checkpoint();}
  }
  for(const k of ['camera','upload'])id(k).onchange=e=>{void load(e.target.files[0]);e.target.value='';};
  id('scanBack').onclick=id('adjustBack').onclick=()=>edit('back');
  id('adjust').onclick=()=>edit('front');
  id('cancelBack').onclick=()=>{++version;showPreview();status('');};
  id('removeBack').onclick=()=>{++version;clearMatch();discardSide('back');showPreview();status('Check the contact details before saving.');};
  id('full').onclick=()=>{corners=image.rectangle();drawHandles();};
  id('rotate').onclick=()=>{turns=(turns+1)%4;status('Preview rotation: '+turns*90+'°');};
  id('review').onclick=()=>{
    try{
      const c=image.correct(original,corners,turns,Number(id('exposure').value));
      let jpeg;
      for(const quality of [.93,.83,.7,.55]){jpeg=c.toDataURL('image/jpeg',quality);if(jpeg.length<=1400000)break;}
      if(jpeg.length>1400000)throw Error('Choose a closer crop.');
      const canvas=document.createElement('canvas');canvas.width=original.width;canvas.height=original.height;
      canvas.getContext('2d').drawImage(original,0,0);
      discardSide(side);
      sides[side]={canvas,file:originalFile,corners:corners.map(p=>p.slice()),turns,exposure:Number(id('exposure').value),jpeg};
      ++version;clearMatch();showPreview();decodeQR(c,sides[side],side);status('Review the image, then read or enter the contact details.');
    }catch(e){status(e.message);}
  };
  id('read').onclick=async()=>{
    const ticket=version,start=matchVersion;
    id('read').disabled=true;status('Reading the printed text…');
    try{
      const chosen=Object.entries(sides).filter(([,v])=>v);
      const [readings]=await Promise.all([
        Promise.allSettled(chosen.map(([,v])=>request('card_extract',{image:v.jpeg}))),
        Promise.all(chosen.map(([,v])=>v.decoded))
      ]);
      if(ticket!==version||start!==matchVersion)return;
      clearMatch();
      for(const [index,[,card]] of chosen.entries()){
        if(readings[index].status==='fulfilled')card.printed=readings[index].value.fields;
        if(card.qr?.kind==='contact')card.useQR=true;
      }
      showChoices(true);renderQR();
      const unread=chosen.filter((_,index)=>readings[index].status==='rejected').map(([key])=>key);
      status(unread.length?'Could not read the '+unread.join(' or ')+'. Enter any missing details.':'Check the transcribed details before saving.');
    }finally{id('read').disabled=false;checkpoint();}
  };
  id('details').oninput=event=>{pendingSave=null;fieldSources.delete(event.target.id);clearMatch();showChoices();status('');};
  id('details').onsubmit=async e=>{
    e.preventDefault();if(saving)return;
    const ticket=++matchVersion,values=Object.fromEntries(fields.map(k=>[k,id(k).value.trim()]));
    id('match').replaceChildren();status('Checking Contacts…');
    try{
      const {match}=await request('card_match',{...values,event_id:eventId});if(ticket!==matchVersion)return;
      const text=document.createElement('p'),save=document.createElement('button');
      text.textContent=match?'Existing contact: '+[match.name,match.company,match.phone,match.email].filter(Boolean).join(' · '):'Save this card and the reviewed details as a new contact?';
      save.textContent=eventId?(match?'Confirm contact & scan next':'Save & scan next'):(match?'Update this contact and save card':'Save contact and card');
      id('match').append(text,save);status('');save.focus();
      const fingerprint=JSON.stringify([values,match?.revision,version]);
      if(intent?.key!==fingerprint)intent={key:fingerprint,id:crypto.randomUUID()};
      save.onclick=async()=>{
        if(saving||ticket!==matchVersion)return;saving=true;
        const controls=[...root.querySelectorAll('input,button,textarea')].filter(b=>!b.disabled);controls.forEach(b=>b.disabled=true);
        try{
          const payload={...values,request_id:intent.id,image:sides.front.jpeg,back_image:sides.back?.jpeg||null,revision:match?.revision||''};
          if(eventId){
            Object.assign(payload,{event_id:eventId,event_note:id('eventNote').value});
            pendingSave=payload;
            if(draft)await draft.write(snapshot());
          }
          const result=await request('card_save',payload);
          pendingSave=null;originalFile=null;
          if(draft)await draft.clear();
          if(eventId)id('discardEventCard').hidden=true;
          ++version;clearMatch();discardSide('front');discardSide('back');fieldSources.clear();side='front';id('details').reset();id('alternatives').replaceChildren();showPicker();
          id('reviewed').hidden=true;id('match').replaceChildren();status('Saved the corrected card with '+values.name+'. ');
          const a=document.createElement('a');a.href='contacts.php?edit_cloud='+result.contact_id;a.textContent='Open contact';const share=document.createElement('a');share.href='my-contact-qr.php';share.textContent='Show my contact QR';
          const follow=document.createElement('a');follow.href='contact-email-followup.php?contact='+result.contact_id+'&scan='+result.scan_id;follow.textContent='Follow up';
          id('status').append(a,' · ',follow,' · ',share);
          window.VP3MeetingNotes(id('scan-meeting-note'),{contact:result.contact_id,scan:result.scan_id,request});
        }catch(err){status(err.message);}finally{saving=false;controls.forEach(b=>b.disabled=false);}
      };
    }catch(err){if(ticket===matchVersion)status(err.message);}
  };
  if(id('startEvent'))id('startEvent').onsubmit=async e=>{
    e.preventDefault();
    if(originalFile||sides.front){status('Save the current card before starting an event.');return;}
    try{await request('event_start',{name:id('eventName').value});location.reload();}catch(err){status(err.message);}
  };
  if(eventId){
    id('finishEvent').onclick=async()=>{
      if(originalFile||sides.front){status('Save or discard the unfinished card before finishing the event.');return;}
      try{await request('event_finish',{event_id:eventId});if(draft)await draft.clear();location.reload();}catch(err){status(err.message);}
    };
    const discard=id('discardEventCard');
    discard.onclick=async()=>{restoring=true;if(draft)await draft.clear();location.reload();};
    for(const name of ['input','click','pointerup','keyup'])root.addEventListener(name,()=>{
      discard.hidden=!originalFile&&!sides.front;
      if(!saving)checkpoint();
    });
    document.addEventListener('visibilitychange',()=>{if(document.hidden)checkpoint();});
    async function restore(){
      restoring=true;
      try{
        draft=await window.VP3EventDraft(Number(root.dataset.owner),eventId);
        const state=await draft.read();if(!state)return;
        if(state.pendingSave){
          try{
            await request('card_save',state.pendingSave);
            await draft.clear();status('Your last card was saved. Scan the next card.');return;
          }catch(err){
            // A changed match needs a fresh review. Transport failures retain the original request.
            if(![403,409,422].includes(err.status))throw err;
            state.pendingSave=null;
          }
        }
        for(const [key,card] of Object.entries(state.cards)){
          const canvas=document.createElement('canvas');await drawFile(card.file,canvas);
          sides[key]={...card,canvas,decoded:Promise.resolve()};
          if(!card.qr){
            const corrected=image.correct(canvas,card.corners,card.turns,Number(card.exposure));
            decodeQR(corrected,sides[key],key);
          }
        }
        side=state.side;originalFile=state.originalFile;
        if(originalFile)await drawFile(originalFile,original);
        for(const k of fields)id(k).value=state.values[k];
        for(const [k,which,value] of state.sources)if(sides[which])fieldSources.set(k,{card:sides[which],value});
        id('eventNote').value=state.note;
        if(sides.front)showPreview();
        if(state.picking||state.cropping){
          id('reviewed').hidden=true;showPicker(side==='back');id('crop').hidden=!state.cropping;
          corners=state.corners;turns=state.turns;id('exposure').value=state.exposure;if(corners.length)drawHandles();
        }
        discard.hidden=false;status('Resumed your unfinished card.');
      }catch(err){
        if(draft){status('Could not restore the card. Reload to retry.');id('draftRetry').hidden=false;id('pickPhoto').hidden=true;id('finishEvent').disabled=true;return;}
        status('Draft storage is unavailable. Keep this tab open until you save the card.');
      }finally{restoring=false;root.inert=false;}
    }
    id('draftRetry').onclick=()=>location.reload();
    void restore();
  }
})();
