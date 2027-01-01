(() => {
  'use strict';
  window.VP3PhoneShare=({request,chat,mediaSubmission})=>{
    const get=id=>document.getElementById(id);
    const dialog=get('phone-share-dialog'),openButton=get('phone-share-open');
    if(!dialog||!openButton)return;
    const field=get('share-text'),destination=get('share-destination'),rows=get('share-items'),status=get('share-status');
    const receiver=new URL('phone-location.php?receive=1',location.href);
    get('share-address').value=receiver.href;
    let device=null,online=false,opened=false,file=null,version=0,list=null,attempt=null,busy=false;
    const nonce=new URL(location.href).searchParams.get('groceries');
    const fitness='https://fitness.vp3.me';
    let grocery=false,started=false,verified=null,reviewed=0;
    const say=text=>{status.textContent=text;};
    function resetReview(){
      version++;list=null;attempt=null;rows.replaceChildren();get('share-add').hidden=true;
    }
    function photo(next){
      file=next;get('share-filename').textContent=file?.name||'';
      get('share-editor').hidden=!file||!device?.editor_access?.enabled;
    }
    function present(){
      if(!online)return;
      dialog.showModal();field.focus();
    }
    function scope(){return {device_id:device.id,generation:device.generation};}
    function reset(){grocery=false;reviewed=0;field.maxLength=10000;
      get('phone-share-heading').textContent='Send this to my agent';
      get('share-chat').hidden=get('share-paste').hidden=false;
      get('share-photo-label').hidden=!device?.editor_access?.enabled;
      resetReview();field.value='';get('share-photo').value='';photo(null);get('share-review').hidden=true;say('');}
    function fail(error){
      say([403,404,409].includes(error.status)?'The list or your access changed. Choose the list again to review.':'Could not complete this step. Check the connection or paste ingredient lines and try again.');
      if([403,404,409].includes(error.status))resetReview();
    }
    // The query contains only a random handshake ID. Fitness revalidates
    // the signed phone invitation before it can release any selected lines.
    async function requestGroceries(){
      if(started || !/^[a-f0-9]{32}$/.test(nonce||'') || !window.opener)return;
      started=true;
      const opener=window.opener,stamp=version,identity=scope();
      const same=()=>online && device?.id===identity.device_id && device.generation===identity.generation && version===stamp;
      try{
        const r=await request('meal_open',{device_id:identity.device_id});
        if(!same())return;
        if(!r.eligible || !r.proof)throw Error();
        function receive(event){
          const data=event.data;
          if(event.origin!==fitness||event.source!==opener||data?.type!=='fitness-items'||data.nonce!==nonce)return;
          window.removeEventListener('message',receive);
          if(!same()||!Array.isArray(data.titles)||!data.titles.length||data.titles.length>300||
             data.titles.some(t=>typeof t!=='string'||!t.trim()||/[\x00-\x1f\x7f]/.test(t)||[...t].length>180))return;
          verified=identity;grocery=true;
          field.maxLength=110000;field.value=data.titles.join('\n');
          get('phone-share-heading').textContent='Review groceries from Fitness';
          get('share-chat').hidden=get('share-photo-label').hidden=get('share-editor').hidden=get('share-paste').hidden=true;
          present();get('share-lists').click();
        }
        window.addEventListener('message',receive);
        setTimeout(()=>window.removeEventListener('message',receive),60000);
        opener.postMessage({type:'vp3-groceries-ready',nonce,proof:r.proof},fitness);
      }catch{
        if(same()){present();say('Use your approved personal Owner phone with a linked Fitness account. No grocery items were transferred.');}
      }
    }
    function incoming(){
      const template=get('share-incoming');
      const data=JSON.parse(template.content.textContent||'{}');template.content.replaceChildren();
      field.value=[...new Set([data.title,data.text,data.url].filter(Boolean))].join('\n');
      if(data.photo){
        const bytes=Uint8Array.from(atob(data.photo.bytes),c=>c.charCodeAt(0));
        photo(new File([bytes],'Shared photo.'+data.photo.mime.split('/')[1],{type:data.photo.mime}));
      }
      say(data.error||'Choose where to send this.');present();
    }
    openButton.onclick=present;
    get('share-close').onclick=()=>dialog.close();
    dialog.addEventListener('close',reset);
    field.oninput=()=>{resetReview();say('');};
    get('share-photo').onchange=e=>photo(e.target.files[0]);
    field.addEventListener('paste',e=>{
      if(!grocery&&e.clipboardData?.files.length){e.preventDefault();photo(e.clipboardData.files[0]);}
    });
    get('share-paste').onclick=async()=>{
      const stamp=version;
      try{
        if(navigator.clipboard.read){
          const entries=await navigator.clipboard.read();if(stamp!==version)return;
          for(const entry of entries){
            const type=entry.types.find(t=>['image/png','image/jpeg','image/webp'].includes(t));
            if(type){const blob=await entry.getType(type);if(stamp===version)photo(new File([blob],'Clipboard photo.'+type.split('/')[1],{type}));return;}
          }
        }
        const text=await navigator.clipboard.readText();if(stamp!==version)return;
        field.value=text;field.dispatchEvent(new Event('input'));
      }catch{if(stamp===version){field.focus();say('Touch and hold in the text field and choose Paste, or use Choose a photo.');}}
    };
    get('share-chat').onclick=async()=>{
      const input=get('phone-chat-input'),text=field.value.trim();
      if(input.value.trim())return say('Finish your current Chat draft first.');
      if(!text||text.length>input.maxLength)return say('Review up to '+input.maxLength+' characters for Chat.');
      const stamp=version;if(!await chat.openChat()||stamp!==version||!online)return;
      input.value=text;input.dispatchEvent(new Event('input',{bubbles:true}));dialog.close();input.focus();
    };
    get('share-editor').onclick=async()=>{
      if(!file||!online||!mediaSubmission?.reviewSharedPhoto(file))return say('Check Editor access, photo size and any unfinished media draft.');
      dialog.close();await chat.openEditor();
    };
    get('share-lists').onclick=async()=>{
      if(!online||busy)return;
      resetReview();const stamp=version;destination.replaceChildren();get('share-review').hidden=true;
      try{
        let cursor;
        do{
          const page=await request('task_lists',{...scope(),...(cursor?{cursor}:{})});
          if(stamp!==version)return;
          for(const row of page.lists.filter(r=>r.can_add))destination.add(new Option(row.name,row.ref));
          cursor=page.next_cursor;
        }while(cursor);
        get('share-review').hidden=!destination.length;
        say(destination.length?'Choose a list and preview the ingredients.':'No list allows this phone to add items.');
      }catch(e){if(stamp===version)fail(e);}
    };
    destination.onchange=resetReview;
    get('share-preview').onclick=async()=>{
      if(!online||!destination.value||busy)return;
      resetReview();const stamp=version,ref=destination.value;
      try{
        const params={...scope(),share_ref:ref};
        const result=await request('task_list_read',params);if(stamp!==version)return;
        if(!result.list.can_add)throw Object.assign(Error(),{status:403});
        let lines=field.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean);
        const url=lines.find(line=>/^https:\/\/\S+$/i.test(line));
        let omitted=0;
        if(url&&!grocery){
          const recipe=await request('task_recipe_preview',{...params,url});if(stamp!==version)return;
          lines=recipe.ingredients;omitted=recipe.omitted;
        }else if(!grocery){
          const heading=lines.findIndex(line=>/^ingredients:?$/i.test(line));
          if(heading>=0)lines=lines.slice(heading+1);
          const end=lines.findIndex(line=>/^(directions|instructions|method):?$/i.test(line));
          if(end>=0)lines=lines.slice(0,end);
          lines=lines.map(line=>line.replace(/^[-•*]\s+/,'')).filter(Boolean);
        }
        if(lines.length>300||lines.some(t=>[...t].length>180))return say('Use up to 300 items, each up to 180 characters. Nothing added.');
        list=result.list;
        for(const line of lines){
          const label=document.createElement('label'),box=document.createElement('input'),title=document.createElement('input');
          box.type='checkbox';box.checked=true;box.setAttribute('aria-label','Include '+line);title.type='text';title.value=line;title.maxLength=180;title.setAttribute('aria-label','Ingredient');
          label.append(box,title);rows.append(label);
        }
        get('share-add').hidden=!lines.length;
        say(lines.length?'Review '+lines.length+' items for '+list.name+'. People with list access can see them. Item and list names may appear in the owner’s Main Feed.'+
          (lines.length>30?' Add up to 30 at a time. Review each remaining batch.':'')+
          (omitted?' '+omitted+' additional lines can be imported separately.':''):'No ingredients found. Paste ingredient lines to continue.');
      }catch(e){if(stamp===version)fail(e);}
    };
    get('share-add').onclick=async()=>{
      if(!online||!list||busy)return;
      const selected=Array.from(rows.children).filter(row=>row.firstChild.checked).map(row=>row.lastChild.value.trim());
      const titles=selected.slice(0,30);
      if(!selected.length||selected.some(t=>!t||[...t].length>180))return say('Select items with titles of 1–180 characters.');
      const params={...scope(),share_ref:list.ref,list_revision:list.revision,share_revision:list.share_revision,titles};
      const signature=JSON.stringify(params);
      if(attempt?.signature!==signature)attempt={signature,id:crypto.randomUUID()};
      const stamp=version;busy=true;get('share-add').disabled=true;
      try{
        if(grocery){
          if(device?.id!==verified?.device_id||device?.generation!==verified.generation)throw Object.assign(Error(),{status:403});
          const access=await request('meal_status',{device_id:device.id});
          if(!online||stamp!==version||!access.eligible)throw Object.assign(Error(),{status:403});
        }
        const result=await request('task_list_import',{...params,request_id:attempt.id});
        if(stamp!==version)return;
        reviewed+=titles.length;
        resetReview();
        if(selected.length>titles.length){
          field.value=selected.slice(titles.length).join('\n');
          say(result.message+' '+reviewed+' items processed. '+(selected.length-titles.length)+' remain. Preview again to refresh list access and review the next batch.');
        }else{
          get('share-review').hidden=true;say(result.message+' '+reviewed+' items processed.');
          if(grocery)field.value='';
          reviewed=0;
        }
      }catch(e){if(stamp===version)fail(e);}
      finally{busy=false;get('share-add').disabled=false;}
    };
    return {bind(next,available){
      if(device&&(next?.id!==device.id||next?.generation!==device.generation)){if(dialog.open)dialog.close();reset();}
      device=next;online=Boolean(device&&available);openButton.hidden=!online;
      if(!online&&dialog.open)dialog.close();
      get('share-photo-label').hidden=grocery||!device?.editor_access?.enabled;
      if(online&&!started)void requestGroceries();
      get('share-editor').hidden=!device?.editor_access?.enabled||!file;
      if(online&&!opened&&new URL(location.href).searchParams.get('receive')==='1'){opened=true;incoming();}
    }};
  };
})();
