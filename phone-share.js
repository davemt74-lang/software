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
    function reset(){resetReview();field.value='';get('share-photo').value='';photo(null);get('share-review').hidden=true;say('');}
    function fail(error){
      say([403,404,409].includes(error.status)?'The list or your access changed. Choose the list again to review.':'Could not complete this step. Check the connection or paste ingredient lines and try again.');
      if([403,404,409].includes(error.status))resetReview();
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
      if(e.clipboardData?.files.length){e.preventDefault();photo(e.clipboardData.files[0]);}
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
        if(url){
          const recipe=await request('task_recipe_preview',{...params,url});if(stamp!==version)return;
          lines=recipe.ingredients;omitted=recipe.omitted;
        }else{
          const heading=lines.findIndex(line=>/^ingredients:?$/i.test(line));
          if(heading>=0)lines=lines.slice(heading+1);
          const end=lines.findIndex(line=>/^(directions|instructions|method):?$/i.test(line));
          if(end>=0)lines=lines.slice(0,end);
          lines=lines.map(line=>line.replace(/^[-•*]\s+/,'')).filter(Boolean);
          omitted=Math.max(0,lines.length-30);lines=lines.slice(0,30);
        }
        list=result.list;
        for(const line of lines){
          const label=document.createElement('label'),box=document.createElement('input'),title=document.createElement('input');
          box.type='checkbox';box.checked=true;box.setAttribute('aria-label','Include '+line);title.type='text';title.value=line;title.maxLength=180;title.setAttribute('aria-label','Ingredient');
          label.append(box,title);rows.append(label);
        }
        get('share-add').hidden=!lines.length;
        say(lines.length?'Review quantities and select what to add to '+list.name+'.'+(omitted?' '+omitted+' additional lines can be imported separately.':''):'No ingredients found. Paste ingredient lines to continue.');
      }catch(e){if(stamp===version)fail(e);}
    };
    get('share-add').onclick=async()=>{
      if(!online||!list||busy)return;
      const titles=Array.from(rows.children).filter(row=>row.firstChild.checked).map(row=>row.lastChild.value.trim());
      if(!titles.length||titles.some(t=>!t||[...t].length>180))return say('Select items with titles of 1–180 characters.');
      const params={...scope(),share_ref:list.ref,list_revision:list.revision,share_revision:list.share_revision,titles};
      const signature=JSON.stringify(params);
      if(attempt?.signature!==signature)attempt={signature,id:crypto.randomUUID()};
      const stamp=version;busy=true;get('share-add').disabled=true;
      try{
        const result=await request('task_list_import',{...params,request_id:attempt.id});
        if(stamp===version){resetReview();get('share-review').hidden=true;say(result.message);}
      }catch(e){if(stamp===version)fail(e);}
      finally{busy=false;get('share-add').disabled=false;}
    };
    return {bind(next,available){
      if(device&&(next?.id!==device.id||next?.generation!==device.generation)){if(dialog.open)dialog.close();reset();}
      device=next;online=Boolean(device&&available);openButton.hidden=!online;
      if(!online&&dialog.open)dialog.close();
      get('share-photo-label').hidden=!device?.editor_access?.enabled;
      get('share-editor').hidden=!device?.editor_access?.enabled||!file;
      if(online&&!opened&&new URL(location.href).searchParams.get('receive')==='1'){opened=true;incoming();}
    }};
  };
})();
