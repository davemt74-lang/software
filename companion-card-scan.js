(() => {
  'use strict';
  const id=k=>document.getElementById(k),root=id('companion-tool'),image=window.VP3CardImage;
  const original=id('original'),outline=id('outline'),status=t=>id('status').textContent=t;
  let corners=[],turns=0,photo='',version=0,matchVersion=0,saving=false,intent=null;
  const fields=['name','company','email','phone'],handles=[];
  async function request(action,data){
    const r=await fetch('api/companion-tools-v1.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({csrf:root.dataset.csrf,owner:Number(root.dataset.owner),action,...data})});
    const result=await r.json();if(!r.ok||!result.ok)throw Error(result.error||'Request failed. Try again.');return result;
  }
  function clearMatch(){matchVersion++;id('match').replaceChildren();intent=null;}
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
  async function load(file){
    if(!file||saving)return;
    const ticket=++version;clearMatch();photo='';id('crop').hidden=id('reviewed').hidden=true;id('details').reset();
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
  id('full').onclick=()=>{corners=image.rectangle();drawHandles();};
  id('rotate').onclick=()=>{turns=(turns+1)%4;status('Preview rotation: '+turns*90+'°');};
  id('review').onclick=()=>{
    try{
      const c=image.correct(original,corners,turns,Number(id('exposure').value));
      for(const quality of [.93,.83,.7,.55]){photo=c.toDataURL('image/jpeg',quality);if(photo.length<=1400000)break;}
      if(photo.length>1400000)throw Error('Choose a closer crop.');
      ++version;clearMatch();id('corrected').src=photo;id('crop').hidden=true;id('reviewed').hidden=false;status('Review the image, then read or enter the contact details.');
    }catch(e){status(e.message);}
  };
  id('adjust').onclick=()=>{++version;clearMatch();id('reviewed').hidden=true;id('crop').hidden=false;status('');};
  id('read').onclick=async()=>{
    const ticket=version,start=matchVersion;id('read').disabled=true;status('Reading the printed text…');
    try{
      const r=await request('card_extract',{image:photo});if(ticket!==version||start!==matchVersion)return;
      fields.forEach(k=>{id(k).value=r.fields[k]||'';});clearMatch();status('Check the transcribed details before saving.');
    }catch(e){if(ticket===version)status(e.message);}finally{id('read').disabled=false;}
  };
  id('details').oninput=()=>{clearMatch();status('');};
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
          const result=await request('card_save',{...values,request_id:intent.id,image:photo,revision:match?.revision||''});
          id('reviewed').hidden=true;id('match').replaceChildren();status('Saved the corrected card with '+values.name+'. ');
          const a=document.createElement('a');a.href='contacts.php?edit_cloud='+result.contact_id;a.textContent='Open contact';id('status').append(a);
        }catch(err){status(err.message);}finally{saving=false;controls.forEach(b=>b.disabled=false);}
      };
    }catch(err){if(ticket===matchVersion)status(err.message);}
  };
})();
