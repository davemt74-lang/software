/* On-device presentation for the current camera visit. The Chat transcript owns no participant cards or portraits. */
(() => {
  'use strict';
  const el=(tag,content='')=>{const node=document.createElement(tag);node.textContent=content;return node;};
  function setText(node,value){if(node.textContent!==value)node.textContent=value;}
  function button(label,action){
    const b=el('button',label);b.type='button';b.addEventListener('click',action);return b;
  }
  const reasonText={
    'no-descriptor':'Face detected. Move into clearer light and face the camera.',
    'no-compatible-samples':'No compatible set of saved face samples on this device.',
    'unrecognized':'This face does not match a saved participant.',
    'ambiguous':'More than one saved profile looks similar.',
    'duplicate':'Two visible people match the same profile.',
    'confirming':'Checking the match across consecutive frames.',
    'dismissed':'The previous identity was dismissed for this visit.',
    'lookup':'Participant profiles are unavailable. Tracking continues.',
  };
  function evidence(row){
    if(row.id){
      if(row.source==='manual_correction')return 'Identity selected for this visit.';
      if(row.source==='self_introduction')return 'Name supplied during this visit.';
      return 'Matched using saved face samples.';
    }
    return reasonText[row.reason]||'Waiting for a confident match.';
  }
  function mount({panelHost,adapter,correct,refreshProfiles,canAct,openCreative}){
    const form=document.getElementById('chatForm'),thread=document.getElementById('chatThread');
    const hasChat=!!(form&&thread&&adapter.isMainChat?.());
    let state={rows:[],choices:[]},selection=null,origin=null,request=0,savePending=false,choicesKey='';
    const modalList=el('div'),rail=el('section'),notice=el('span'),avatars=el('div');
    const card=el('section'),heading=el('h3','Participants in view'),summary=el('p'),list=el('div');
    rail.className='vp3-live-rail';rail.setAttribute('aria-label','Agent Eyes camera tracking');
    avatars.className='vp3-live-avatars';notice.setAttribute('role','status');rail.append(notice,avatars);
    card.className='vp3-live-card';card.setAttribute('aria-label','Live participant card');
    card.append(heading,summary,list);rail.hidden=card.hidden=true;
    modalList.className=list.className='vp3-live-people';panelHost.append(modalList);
    if(hasChat){form.before(rail);thread.append(card);}
    const detail=el('section'),title=el('h4'),why=el('p'),sampleStatus=el('p'),status=el('p');
    detail.className='vp3-live-detail';detail.hidden=true;title.tabIndex=-1;status.setAttribute('role','status');
    const edit=el('form'),name=el('input'),note=el('textarea'),save=el('button','Save changes');
    edit.className='vp3-live-edit';name.maxLength=120;name.required=true;note.rows=2;note.maxLength=1000;save.type='submit';
    function field(label,input){const node=el('label',label);node.append(input);return node;}
    edit.append(field('Participant name',name),field('Conversation note',note),save);
    const choices=el('select'),apply=button('Apply to this visit',()=>{
      const current=selectedRow();if(!current||!canAct()||choices.value==='choose')return;
      const inModal=detail.parentNode===panelHost,trigger=origin;
      if(!correct(current.track,current.id,choices.value)){setText(status,'This track or profile changed. Select a current participant.');return;}
      const updated=state.rows.find(row=>row.track===current.track);
      if(updated){openRow(updated,trigger?.isConnected?trigger:null,inModal);setText(status,'Identity updated for this visit.');}
    });
    const correction=el('details'),correctionTitle=el('summary','Correct identity');
    correction.append(correctionTitle,field('Identity for this camera visit',choices),apply);
    const close=button('Close details',()=>clearDetails(true));
    const creative=button('Creative images',()=>{const row=selectedRow();if(row?.id&&canAct())openCreative?.(row.id);});
    detail.append(title,why,sampleStatus,edit,creative,correction,status,close);
    function selectedRow(){
      return selection&&state.rows.find(row=>row.track===selection.track&&row.id===selection.id);
    }
    function clearDetails(restore=false){
      const previous=origin;
      request++;selection=null;origin=null;savePending=false;choicesKey='';
      detail.hidden=true;name.value=note.value='';sampleStatus.textContent=status.textContent='';
      correction.open=false;choices.replaceChildren();detail.remove();
      if(restore&&previous?.isConnected)previous.focus({preventScroll:true});
    }
    function paintChoices(row){
      const key=JSON.stringify([row.id,state.choices,state.rows.map(r=>r.id).filter(Boolean).sort()]);
      if(choicesKey===key)return;
      choicesKey=key;
      const before=choices.options.length?choices.value:'choose',busy=new Set(state.rows.filter(r=>r.track!==row.track).map(r=>r.id));
      choices.replaceChildren(new Option('Choose identity','choose'),new Option('Unidentified',''));
      for(const p of state.choices){
        if(!busy.has(p.id)&&p.id!==row.id){
          const duplicate=state.choices.some(other=>other.id!==p.id&&other.name===p.name);
          choices.add(new Option(duplicate?p.name+' · #'+p.id:p.name,p.id));
        }
      }
      choices.value=Array.from(choices.options).some(o=>o.value===before)?before:'choose';
      apply.disabled=choices.value==='choose';correction.hidden=!state.verified;
    }
    choices.addEventListener('change',()=>{apply.disabled=choices.value==='choose';});
    function paintDetails(row){
      setText(title,row.label);setText(why,evidence(row)+(row.speaking?' Recent voice match.':''));
      paintChoices(row);
    }
    function openRow(row,trigger,inModal){
      if(!canAct())return;
      if(!inModal&&hasChat)thread.append(card);
      const same=selectedRow();
      if(same&&same.track===row.track&&same.id===row.id){
        origin=trigger;(inModal?panelHost:card).append(detail);title.focus();return;
      }
      clearDetails();origin=trigger;selection={track:row.track,id:row.id};
      detail.hidden=false;(inModal?panelHost:card).append(detail);
      paintDetails(row);edit.hidden=!row.id;creative.hidden=!row.id||!openCreative;name.disabled=note.disabled=save.disabled=true;
      title.focus();
      if(!row.id)return;
      const token=request;
      setText(status,'Loading participant details…');
      Promise.resolve().then(()=>adapter.participantDetails(row.id)).then(person=>{
        if(token!==request||!selectedRow()||!canAct())return;
        if(String(person?.id)!==row.id)throw Error();
        name.value=person.name;note.value=person.note||'';
        name.disabled=note.disabled=save.disabled=false;setText(status,'');
      }).catch(()=>{if(token===request)setText(status,'Participant details are unavailable. Close and reopen to retry.');});
      setText(sampleStatus,row.photoCount+' saved '+(row.photoCount===1?'photo':'photos')+' on this device.');
      if(adapter.loadVoiceProfiles)Promise.resolve().then(()=>adapter.loadVoiceProfiles()).then(profiles=>{
        if(token!==request||!selectedRow()||!canAct())return;
        const voice=profiles.find(p=>String(p.id)===row.id);
        const count=voice?.voiceConsent?(voice.voiceEmbeddings?.length||0)+(voice.voiceTrainedProfile?.embeddings?.length||0):0;
        setText(sampleStatus,row.photoCount+' saved '+(row.photoCount===1?'photo':'photos')+' · '+count+' saved voice '+(count===1?'sample':'samples')+' on this device.');
      }).catch(()=>{if(token===request)setText(sampleStatus,row.photoCount+' saved photos · Voice profile unavailable.');});
    }
    edit.addEventListener('submit',async event=>{
      event.preventDefault();
      const row=selectedRow(),token=request;
      if(!row?.id||savePending||!canAct()||!name.value.trim()||save.disabled)return;
      const isCurrent=()=>token===request&&!!selectedRow()&&canAct();
      savePending=true;save.disabled=true;setText(status,'Saving…');
      try{
        await adapter.saveParticipantDetails({id:row.id,name:name.value.trim(),note:note.value.trim(),isCurrent});
        if(!isCurrent())return;
        window.VP3ParticipantContinuity?.clearSelection?.();
        window.VP3ParticipantContinuity?.invalidate?.();
        window.dispatchEvent(new Event('vp3:participant-memory-changed'));
        await refreshProfiles();
        if(isCurrent())setText(status,'Participant details saved.');
      }catch(error){if(isCurrent())setText(status,error?.message||'Participant changes could not be saved.');}
      finally{if(token===request){savePending=false;save.disabled=false;}}
    });
    function makeList(host,compact,inModal){
      const items=new Map();
      return rows=>{
        for(const [track,item] of items)if(!rows.some(r=>r.track===track)){item.b.remove();items.delete(track);}
        for(const row of rows){
          let item=items.get(row.track);
          if(!item){
            const b=button('',()=>{const current=state.rows.find(r=>r.track===row.track);if(current)openRow(current,b,inModal);});
            const pic=el('span'),initial=el('span'),img=el('img'),label=el('span');
            b.className='vp3-live-person';b.dataset.track=row.track;pic.className='vp3-live-picture';
            img.alt='';img.hidden=true;img.addEventListener('error',()=>{img.hidden=true;initial.hidden=false;});
            pic.append(initial,img);b.append(pic);if(!compact)b.append(label);
            item={b,initial,img,label};items.set(row.track,item);host.append(b);
          }
          const {b,initial,img,label}=item;
          const description=row.label+(row.speaking?' · Recent voice match':row.id?' · In view':' · Unidentified');
          setText(label,description);b.setAttribute('aria-label',description+' — Open participant details');b.title=description;
          b.dataset.speaking=String(row.speaking);setText(initial,row.id?(Array.from(row.label.trim())[0]||'?'):'?');
          if(row.photo&&img.getAttribute('src')!==row.photo){img.src=row.photo;img.hidden=false;}
          if(!row.photo){img.removeAttribute('src');img.hidden=true;}
          initial.hidden=!img.hidden;
        }
      };
    }
    const modal=makeList(modalList,false,true),chat=makeList(list,false,false),icons=makeList(avatars,true,false);
    return {update(next){
      state=next;
      const visible=hasChat&&next.active&&next.chat;
      if(visible&&rail.hidden)thread.append(card);
      rail.hidden=card.hidden=!visible;
      modal(next.rows);chat(visible?next.rows:[]);icons(visible?next.rows:[]);
      const count=next.rows.length,people=count===1?'1 participant':count+' participants';
      const tracking=count?'Tracking '+people:next.fresh?'Camera on · No participants in view':'Camera on · Waiting for a fresh frame';
      setText(notice,visible?tracking:'');
      const recent=next.rows.find(r=>r.speaking);
      setText(summary,visible?(recent?'Recent speaker · '+recent.label:count?'Waiting for a speaker match.':tracking):'');
      if(selection){
        const row=selectedRow();
        if(!row||(!visible&&detail.parentNode===card))clearDetails();
        else paintDetails(row);
      }
    }};
  }
  window.VP3EyesLiveParticipants={mount};
})();
