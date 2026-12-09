(() => {
  'use strict';
  const id=k=>document.getElementById(k),root=id('companion-tool'),image=window.VP3CardImage;
  const original=id('original'),outline=id('outline'),status=t=>id('status').textContent=t;
  let corners=[],turns=0,side='front',version=0,matchVersion=0,saving=false,intent=null;
  const sides={front:null,back:null};
  const fields=['name','company','email','phone'],handles=[];
  async function request(action,data){
    const r=await fetch('api/companion-tools-v1.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({csrf:root.dataset.csrf,owner:Number(root.dataset.owner),action,...data})});
    const result=await r.json();if(!r.ok||!result.ok)throw Error(result.error||'Request failed. Try again.');return result;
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
      card.qr=result;renderQR();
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
    original.width=saved.canvas.width;original.height=saved.canvas.height;
    original.getContext('2d').drawImage(saved.canvas,0,0);
    corners=saved.corners.map(p=>p.slice());turns=saved.turns;id('exposure').value=saved.exposure;drawHandles();
  }
  async function load(file){
    if(file)id('scan-meeting-note').replaceChildren();
    if(!file||saving)return;
    const ticket=++version;clearMatch();id('crop').hidden=true;
    const url=URL.createObjectURL(file);
    try{
      if(file.size>30*1024*1024)throw Error('Choose a photo under 30 MB.');
      const pic=new Image();pic.src=url;await pic.decode();if(ticket!==version)return;
      const scale=Math.min(1,1800/Math.max(pic.naturalWidth,pic.naturalHeight));
      original.width=Math.round(pic.naturalWidth*scale);original.height=Math.round(pic.naturalHeight*scale);
      original.getContext('2d').drawImage(pic,0,0,original.width,original.height);
      corners=image.detect(original);turns=0;id('exposure').value=0;drawHandles();id('crop').hidden=false;status('');
    }catch(e){if(ticket===version)status('Could not open the photo. Choose a JPEG, PNG, or another image this browser can display.');}
    finally{URL.revokeObjectURL(url);}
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
      sides[side]={canvas,corners:corners.map(p=>p.slice()),turns,exposure:Number(id('exposure').value),jpeg};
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
    }finally{id('read').disabled=false;}
  };
  id('details').oninput=event=>{fieldSources.delete(event.target.id);clearMatch();showChoices();status('');};
  id('details').onsubmit=async e=>{
    e.preventDefault();if(saving)return;
    const ticket=++matchVersion,values=Object.fromEntries(fields.map(k=>[k,id(k).value.trim()]));
    id('match').replaceChildren();status('Checking Contacts…');
    try{
      const {match}=await request('card_match',values);if(ticket!==matchVersion)return;
      const text=document.createElement('p'),save=document.createElement('button');
      text.textContent=match?'Existing contact: '+[match.name,match.company,match.phone,match.email].filter(Boolean).join(' · '):'Save this card and the reviewed details as a new contact?';
      save.textContent=match?'Update this contact and save card':'Save contact and card';
      id('match').append(text,save);status('');save.focus();
      const fingerprint=JSON.stringify([values,match?.revision,version]);
      if(intent?.key!==fingerprint)intent={key:fingerprint,id:crypto.randomUUID()};
      save.onclick=async()=>{
        if(saving||ticket!==matchVersion)return;saving=true;
        const controls=[...root.querySelectorAll('input,button')].filter(b=>!b.disabled);controls.forEach(b=>b.disabled=true);
        try{
          const result=await request('card_save',{...values,request_id:intent.id,image:sides.front.jpeg,back_image:sides.back?.jpeg||null,revision:match?.revision||''});
          ++version;clearMatch();discardSide('front');discardSide('back');fieldSources.clear();side='front';id('details').reset();id('alternatives').replaceChildren();showPicker();
          id('reviewed').hidden=true;id('match').replaceChildren();status('Saved the corrected card with '+values.name+'. ');
          const a=document.createElement('a');a.href='contacts.php?edit_cloud='+result.contact_id;a.textContent='Open contact';const share=document.createElement('a');share.href='my-contact-qr.php';share.textContent='Show my contact QR';
          id('status').append(a, ' · ', share);
          window.VP3MeetingNotes(id('scan-meeting-note'),{contact:result.contact_id,scan:result.scan_id,request});
        }catch(err){status(err.message);}finally{saving=false;controls.forEach(b=>b.disabled=false);}
      };
    }catch(err){if(ticket===matchVersion)status(err.message);}
  };
})();
