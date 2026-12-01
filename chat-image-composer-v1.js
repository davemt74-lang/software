(() => {
  'use strict';
  const cfg=window.VP3_IMAGE_COMPOSER_V1,form=document.getElementById('chatForm');
  const shell=document.getElementById('chatComposerShell'),input=document.getElementById('chatInput');
  const tools=document.getElementById('chatToolsContent');
  if(!cfg||!form||!shell||!input||!tools||window.VP3ImageComposer)return;
  const owner=String(cfg.ownerKey||''),agent=Number(cfg.agentId||0),binding=String(cfg.workingAttentionBinding||'');
  const csrf=String(cfg.csrf||''),limit=4*1024*1024;
  const runtime=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87;
  const currentId=()=>Number(runtime()?.conversationId?.()||0);
  let selection=null,operation=null,offeredImage=null,revision=0,restoreKey='',restoreFailure='';
  const make=(tag,text,cls)=>{const el=document.createElement(tag);if(text)el.textContent=text;if(cls)el.className=cls;return el;};
  const section=make('section',null,'vp3-image-upload-tool');
  const upload=make('button','Upload base image','vp3-image-upload-button');upload.type='button';
  const hint=make('p','Start an image prompt from your own photo or artwork.');
  const file=make('input');file.type='file';file.accept='image/png,image/jpeg,image/webp';file.hidden=true;file.setAttribute('aria-label','Choose base image');
  const toolStatus=make('p',null,'vp3-image-upload-status');toolStatus.setAttribute('role','status');toolStatus.setAttribute('aria-live','polite');
  section.append(upload,hint,file,toolStatus);tools.prepend(section);
  const chip=make('section',null,'vp3-image-reference');chip.hidden=true;chip.setAttribute('aria-label','Base image for your next prompt');
  shell.insertBefore(chip,form);
  const choice=make('section',null,'vp3-image-reference-choice');choice.hidden=true;choice.setAttribute('aria-label','Use the viewed image as an editing base');
  const referenceStatus=make('p',null,'vp3-image-reference-status');referenceStatus.setAttribute('role','status');referenceStatus.setAttribute('aria-live','polite');
  shell.insertBefore(choice,chip);shell.insertBefore(referenceStatus,form);
  let spaceFrame=0;
  function reserveComposerSpace(){
    if(spaceFrame)return;
    spaceFrame=requestAnimationFrame(()=>{
      spaceFrame=0;
      const thread=document.getElementById('chatThread');if(!thread)return;
      // Some layouts float the footer; the tools layout keeps it in the grid.
      // Reserve only an actual overlap, so a tall in-flow composer cannot
      // create a second footer-sized gap and hide the last image above Chat.
      const active=!chip.hidden||!choice.hidden||Boolean(referenceStatus.textContent);
      const overlap=active&&shell.isConnected&&shell.getClientRects().length
        ?Math.max(0,thread.getBoundingClientRect().bottom-shell.getBoundingClientRect().top):0;
      if(overlap>0){
        thread.style.setProperty('--vp3-image-composer-space',Math.ceil(overlap+16)+'px');
        thread.setAttribute('data-vp3-image-composer-space','');
      }else{
        thread.style.removeProperty('--vp3-image-composer-space');
        thread.removeAttribute('data-vp3-image-composer-space');
      }
    });
  }
  if(typeof ResizeObserver==='function')new ResizeObserver(reserveComposerSpace).observe(shell);
  window.addEventListener('resize',reserveComposerSpace,{passive:true});
  input.addEventListener('input',reserveComposerSpace);

  function identity(){
    const live=window.STONEFELLOW_CHAT;
    return String(live?.userId||'')===owner&&Number(live?.agentId||0)===agent
      &&String(live?.csrf||'')===csrf&&String(live?.workingAttentionBinding||'')===binding;
  }
  function available(){
    const chat=runtime();
    return identity()&&!input.disabled&&chat?.isReady?.()&&!chat.isRestoring?.()&&!chat.isBusy?.()
      &&!chat.hasInitiativeReply?.()&&!window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function sourceSelection(){return window.VP3ChatSources?.hasSelection?.()===true||runtime()?.hasGmailCaptureDraft?.()===true;}
  function selectedPhotos(){return selection?.references?.map(item=>item.asset)||[];}
  function storageKey(cid){return 'vp3:image-base:'+owner+':'+agent+':'+cid;}
  function forget(cid){try{sessionStorage.removeItem(storageKey(cid));}catch{}}
  function remember(){
    if(!selection)return;
    if(selection.canvasTarget){forget(selection.conversationId);return;}
    try{sessionStorage.setItem(storageKey(selection.conversationId),JSON.stringify(selection.references
      ?{assetIds:selection.references.map(item=>item.asset.id),referenceRevisions:selection.references.map(item=>item.revision),binding}
      :{assetId:selection.asset.id,binding}));}catch{}
  }
  function message(text){toolStatus.textContent=text||'';}
  function referenceMessage(text){referenceStatus.textContent=text||'';reserveComposerSpace();}
  function safeAsset(asset){
    if(!asset||!Number.isSafeInteger(asset.id)||asset.id<1||asset.media_type!=='photo'||!asset.available)return null;
    try{
      const url=new URL(asset.url,location.href);
      const expected=new URL(cfg.mediaFileEndpoint,location.href);
      if(url.origin!==location.origin||url.username||url.password||url.hash||url.pathname!==expected.pathname||url.searchParams.getAll('id').length!==1||url.searchParams.get('id')!==String(asset.id)
        ||[...url.searchParams.keys()].some(key=>key!=='id'))return null;
      return {...asset,url:url.href};
    }catch{return null;}
  }
  function currentOffer(offer){
    try{return offeredImage===offer&&identity()&&offer.conversationId===currentId()
      &&offer.agentId===agent&&offer.ownerKey===owner&&!window.VP3ParticipantContinuity?.selectedContext?.()
      &&offer.isCurrent()===true;}catch{return false;}
  }
  function retireOffer(viewToken){
    if(!offeredImage||offeredImage.viewToken!==viewToken)return false;
    if(operation?.kind==='selection'&&operation.offer===offeredImage){operation.controller.abort();operation=null;}
    offeredImage=null;referenceMessage('');return true;
  }
  function renderChoice(){
    const focused=choice.contains(document.activeElement);
    if(offeredImage&&!currentOffer(offeredImage))retireOffer(offeredImage.viewToken);
    choice.replaceChildren();
    const offer=offeredImage,pending=Boolean(offer&&operation?.kind==='selection'&&operation.offer===offer);
    choice.hidden=!offer||!pending&&selection?.asset.id===offer.asset.id;
    if(choice.hidden)return;
    const preview=make('img');preview.src=offer.asset.url;preview.alt='Viewed image available as an editing base';preview.width=48;preview.height=48;
    const text=make('div');text.append(make('strong',pending?'Checking selected image…':offer.count>1?'Image '+(offer.index+1)+' of '+offer.count:'Viewed image'),make('span',offer.asset.title||'Saved image'));
    const use=make('button',pending?'Cancel':selection?.references?'Use as single editing base':selection?'Replace base image':'Use this image');use.type='button';
    if(pending)use.setAttribute('aria-label','Cancel image selection');
    use.disabled=Boolean(operation&&!pending);
    use.addEventListener('click',event=>{
      if(!event.isTrusted||!currentOffer(offer))return;
      if(pending&&operation?.offer===offer){operation.controller.abort();operation=null;render();referenceMessage('Image selection cancelled. Your draft is kept.');}
      else void attachOfferedImage(offer);
    });
    choice.append(preview,text,use);choice.setAttribute('aria-busy',String(pending));
    if(focused)use.focus({preventScroll:true});
  }
  function render(){
    reserveComposerSpace();
    renderChoice();
    chip.replaceChildren();chip.hidden=!restoreFailure&&!selection&&(!operation||operation.kind==='selection');
    if(chip.hidden)return;
    if(restoreFailure){
      chip.append(make('p',restoreFailure));
      const remove=make('button','Remove unavailable references');remove.type='button';
      remove.addEventListener('click',()=>{clear(true);input.focus();});chip.append(remove);return;
    }
    if(selection){
      if(selection.references){
        chip.classList.add('vp3-image-reference-group');chip.setAttribute('aria-label','Reference photos for your next image');
        const header=make('div',null,'vp3-image-reference-group-header');header.append(make('strong',selection.references.length+' reference photo'+(selection.references.length===1?'':'s')));
        const add=make('button','Add photos');add.type='button';add.disabled=Boolean(operation);
        add.addEventListener('click',()=>{
          const bound=runtime()?.mediaCommandContext?.();
          if(bound&&!operation)window.VP3MediaCommands?.open?.('images',bound);
        });header.append(add);chip.append(header);
        const photos=make('div',null,'vp3-image-reference-photos');
        selection.references.forEach((item,index)=>{
          const photo=make('div',null,'vp3-image-reference-photo');photo.dataset.imageReferenceId=String(item.asset.id);
          const preview=make('a');preview.href=item.asset.url;preview.target='_blank';preview.rel='noopener';preview.setAttribute('aria-label','Preview Reference '+(index+1)+': '+item.asset.title);
          const image=make('img');image.src=item.asset.url;image.alt=item.asset.title;image.width=48;image.height=48;preview.append(image);
          const label=make('span','Reference '+(index+1));
          const remove=make('button','×');remove.type='button';remove.disabled=Boolean(operation);remove.setAttribute('aria-label','Remove Reference '+(index+1));
          remove.addEventListener('click',()=>{
            if(!available()||operation)return;
            const remaining=selection.references.filter(row=>row.asset.id!==item.asset.id);
            if(!remaining.length){clear(true);input.focus();return;}
            selection={...selection,references:remaining,asset:remaining[0].asset,selectionId:++revision};remember();render();
            if(input.value.trim())referenceMessage('Reference numbers changed. Review the photo numbers in your prompt before sending.');
          });photo.append(preview,label,remove);photos.append(photo);
        });chip.append(photos);
        chip.append(make('p','Describe the new image and how to use each reference.','vp3-image-reference-group-hint'));
        return;
      }
      chip.classList.remove('vp3-image-reference-group');chip.setAttribute('aria-label','Base image for your next prompt');
      const preview=make('img');preview.src=selection.asset.url;preview.alt='Selected base image';preview.width=48;preview.height=48;
      const text=make('div');text.append(make('strong',selection.canvasLabel||'Base image'),make('span',selection.asset.title||'Uploaded image'));
      chip.append(preview,text);
    }else if(operation){
      const shimmer=make('span',null,'vp3-image-upload-indicator');shimmer.setAttribute('aria-hidden','true');
      const text=make('div');text.append(make('strong',operation.label),make('span',operation.name||''));
      const progress=make('progress');progress.max=100;progress.value=operation.progress;progress.setAttribute('aria-label','Base image upload progress');
      text.append(progress);chip.append(shimmer,text);
    }
    const remove=make('button','×');remove.type='button';remove.setAttribute('aria-label',selection?'Remove base image':'Cancel base image upload');
    remove.addEventListener('click',()=>{clear(true);referenceMessage('');input.focus();});chip.append(remove);
  }
  function clear(removeSaved=false){
    const cid=selection?.conversationId||operation?.conversationId||currentId();
    revision++;operation?.controller.abort();operation=null;selection=null;restoreFailure='';
    if(removeSaved&&cid>0)forget(cid);
    file.value='';referenceMessage('');render();
  }
  function owned(op){
    return operation===op&&!op.controller.signal.aborted&&identity()&&currentId()===op.conversationId;
  }
  async function jsonRequest(endpoint,body,op,{multipart=false}={}){
    const headers=multipart?{'X-VP3-Media-Owner':owner}:{'Content-Type':'application/json','X-VP3-Working-Attention':binding};
    const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers,
      body:multipart?body:JSON.stringify(body),signal:op.controller.signal});
    const data=await response.json().catch(()=>({ok:false,error:'The image response could not be read.'}));
    if(!owned(op))throw new DOMException('Chat changed.','AbortError');
    if(!response.ok||!data.ok)throw new Error(data.error||'The image could not be attached.');
    return data;
  }
  async function validate(assetId,op){
    const data=await jsonRequest(cfg.endpoint,{action:'reference',csrf_token:csrf,agent_id:agent,
      conversation_id:op.conversationId,asset_id:assetId},op);
    const asset=safeAsset(data.asset);
    if(!asset||asset.id!==assetId||data.reference?.asset_id!==asset.id)throw new Error('The base image could not be verified.');
    return asset;
  }
  async function validateReferences(ids,op,expected=null){
    if(!Array.isArray(ids)||ids.length<1||ids.length>4||new Set(ids).size!==ids.length
      ||ids.some(id=>!Number.isSafeInteger(id)||id<1))throw new Error('Choose up to four different reference photos.');
    const data=await jsonRequest(cfg.endpoint,{action:'references',csrf_token:csrf,agent_id:agent,
      conversation_id:op.conversationId,asset_ids:ids},op);
    if(!Array.isArray(data.assets)||!Array.isArray(data.references)||data.assets.length!==ids.length||data.references.length!==ids.length)throw new Error('The reference photos could not be verified.');
    return ids.map((id,index)=>{
      const asset=safeAsset(data.assets[index]),source=data.references[index];
      if(!asset||asset.id!==id||source?.asset_id!==id||!/^[a-f0-9]{64}$/.test(source?.revision||'')
        ||expected&&expected[index]!==source.revision)throw new Error('A reference photo changed. Review your selected photos again.');
      return {asset,revision:source.revision};
    });
  }
  async function attachReferences(candidates,{conversationId,agentId,ownerKey,isCurrent,signal}={}){
    if(!Array.isArray(candidates)||candidates.length<1||candidates.length>4||candidates.some(item=>!safeAsset(item)))throw new Error('Choose up to four available reference photos.');
    if(sourceSelection())throw new Error('Finish or remove the selected email and capture sources before attaching photo references.');
    const current=()=>{
      try{return typeof isCurrent==='function'&&!signal?.aborted&&isCurrent()===true&&available()&&!sourceSelection()
        &&conversationId===currentId()&&agentId===agent&&String(ownerKey)===owner;}catch{return false;}
    };
    if(!current())return false;
    if(operation)throw new Error('Finish the current image attachment before choosing photos.');
    const op={kind:'selection',conversationId,controller:new AbortController()};operation=op;referenceMessage('');render();
    const abort=()=>op.controller.abort();signal?.addEventListener('abort',abort,{once:true});
    const timer=setTimeout(()=>{op.timedOut=true;op.controller.abort();},30000);
    try{
      const references=await validateReferences(candidates.map(item=>item.id),op);
      if(!owned(op)||!current())return false;
      const changedNumbers=Boolean(selection?.references&&JSON.stringify(selection.references.map(item=>item.asset.id))!==JSON.stringify(references.map(item=>item.asset.id)));
      selection={references,asset:references[0].asset,conversationId,selectionId:++revision};operation=null;restoreFailure='';
      if(offeredImage)retireOffer(offeredImage.viewToken);
      remember();render();referenceMessage(changedNumbers&&input.value.trim()
        ?'Reference numbers changed. Review the photo numbers in your prompt before sending.'
        :references.length+' reference photos attached. Describe your new image in Chat.');return true;
    }catch(error){
      if(!current()||signal?.aborted||error.name==='AbortError'&&!op.timedOut)return false;
      throw new Error(op.timedOut?'The reference check timed out. Your draft and previous photos are kept.':error.message);
    }finally{clearTimeout(timer);signal?.removeEventListener('abort',abort);if(operation===op){operation=null;render();}}
  }
  async function attachOfferedImage(offer){
    if(!currentOffer(offer))return false;
    if(sourceSelection()){referenceMessage('Finish or remove the selected email and capture sources before attaching an image.');return false;}
    if(!available()||operation){referenceMessage('Finish the current Chat action before attaching this image.');return false;}
    const op={kind:'selection',offer,conversationId:offer.conversationId,controller:new AbortController()};
    operation=op;referenceMessage('');render();
    const timer=setTimeout(()=>{op.timedOut=true;op.controller.abort();},30000);
    try{
      const asset=await validate(offer.asset.id,op);
      if(!owned(op)||!currentOffer(offer)||!available()){
        if(operation===op){operation=null;render();}return false;
      }
      selection={asset,conversationId:offer.conversationId,selectionId:++revision};operation=null;remember();render();
      referenceMessage('Base image attached. Your draft is kept.');input.focus({preventScroll:true});return true;
    }catch(error){
      if(operation===op){
        operation=null;render();
        if(currentOffer(offer))referenceMessage(op.timedOut?'The image check timed out. Your current base and draft are kept.':error.name==='AbortError'?'Image selection cancelled. Your draft is kept.':error.message);
      }
      return false;
    }finally{clearTimeout(timer);}
  }
  async function attachLibraryImage(candidate,{conversationId,agentId,ownerKey,isCurrent,signal}={}){
    if(sourceSelection())throw new Error('Finish or remove the selected email and capture sources before attaching an image.');
    const photo=safeAsset(candidate);
    if(!photo||!['image/jpeg','image/png','image/webp'].includes(photo.mime_type))throw new Error('Choose an available JPEG, PNG or WebP image.');
    if(typeof isCurrent!=='function'||conversationId!==currentId()||agentId!==agent||String(ownerKey)!==owner)return false;
    const current=()=>{
      try{return !signal?.aborted&&isCurrent()===true&&available()&&conversationId===currentId()
        &&agentId===agent&&String(ownerKey)===owner;}catch{return false;}
    };
    if(!current())return false;
    if(operation)throw new Error('Finish the current image attachment before choosing another.');
    const op={kind:'selection',conversationId,controller:new AbortController()};
    const abort=()=>{
      op.controller.abort();
      if(operation===op){operation=null;render();}
    };
    operation=op;referenceMessage('');render();
    signal?.addEventListener('abort',abort,{once:true});
    const timer=setTimeout(()=>{op.timedOut=true;op.controller.abort();},30000);
    try{
      const asset=await validate(photo.id,op);
      if(!owned(op)||!current())return false;
      selection={asset,conversationId,selectionId:++revision};operation=null;
      if(offeredImage)retireOffer(offeredImage.viewToken);
      remember();render();referenceMessage('Base image attached. Your draft is kept.');
      return true;
    }catch(error){
      if(!current()||signal?.aborted||error.name==='AbortError'&&!op.timedOut)return false;
      throw new Error(op.timedOut?'The image check timed out. Your current base and draft are kept.':error.message);
    }finally{
      clearTimeout(timer);signal?.removeEventListener('abort',abort);
      if(operation===op){operation=null;render();}
    }
  }
  async function uploadFile(chosen){
    if(!chosen)return;
    if(sourceSelection()){message('Finish or remove the selected email and capture sources before attaching an image.');return;}
    if(!available()||operation){message('Finish the current Chat action before attaching an image.');return;}
    if(!['image/png','image/jpeg','image/webp'].includes(chosen.type)||chosen.size<1||chosen.size>limit){
      message('Choose a PNG, JPG or WebP image up to 4 MB.');file.value='';return;
    }
    if(selection){message('Remove the current base image before choosing another.');file.value='';return;}
    const startRevision=revision;
    let cid=currentId();
    if(!cid){try{cid=await runtime()?.ensureConversation?.();}catch(error){message(error.message);return;}}
    if(!cid||revision!==startRevision||!available()||currentId()!==cid){message('Wait for Chat to finish opening, then choose your image.');return;}
    const op={conversationId:cid,controller:new AbortController(),label:'Uploading base image…',name:chosen.name,progress:0};
    operation=op;message('');referenceMessage('');render();
    const timer=setTimeout(()=>op.controller.abort(),90000);
    const post=async(action,fields={})=>{
      const body=new FormData();body.set('action',action);body.set('csrf_token',csrf);
      for(const [key,value] of Object.entries(fields))body.set(key,value);
      return jsonRequest(cfg.uploadEndpoint,body,op,{multipart:true});
    };
    try{
      const begin=await post('begin',{media_type:'photo',mime_type:chosen.type,title:chosen.name,
        original_name:chosen.name,source:'chat_image_reference'});
      if(!/^[a-f0-9]{32}$/.test(begin.token))throw new Error('The upload could not be started.');
      const size=Math.min(1024*1024,Number.isSafeInteger(begin.chunk_size)&&begin.chunk_size>0?begin.chunk_size:1024*1024);
      const total=Math.ceil(chosen.size/size);
      for(let index=0;index<total;index++){
        await post('chunk',{token:begin.token,index:String(index),total_chunks:String(total),
          chunk:chosen.slice(index*size,Math.min(chosen.size,(index+1)*size),chosen.type)});
        op.progress=Math.round(Math.min(chosen.size,(index+1)*size)/chosen.size*100);render();
      }
      op.label='Checking base image…';render();
      const finished=await post('finish',{token:begin.token});
      if(!Number.isSafeInteger(finished.asset?.id))throw new Error('The uploaded image could not be verified.');
      const asset=await validate(finished.asset.id,op);
      if(!owned(op))return;
      selection={asset,conversationId:cid,selectionId:++revision};operation=null;remember();render();
      message('Base image attached. Describe the image or changes you want in Chat.');
      document.getElementById('chatToolsPanel')?.querySelector('[aria-label="Close chat tools"]')?.click();
      input.focus();
    }catch(error){
      if(operation===op){operation=null;render();message(error.name==='AbortError'?'The upload stopped. Your prompt is kept.':error.message);}
    }finally{clearTimeout(timer);file.value='';}
  }
  async function restore(){
    const cid=currentId(),key=storageKey(cid);
    if(cid<1||!identity()||selection||operation||restoreKey===key)return;
    restoreKey=key;
    let saved;try{saved=JSON.parse(sessionStorage.getItem(key)||'null');}catch{}
    if(!saved)return;
    const multiple=Array.isArray(saved.assetIds);
    if(saved.binding!==binding||(!multiple&&(!Number.isSafeInteger(saved.assetId)||saved.assetId<1))
      ||multiple&&(!Array.isArray(saved.referenceRevisions)||saved.referenceRevisions.length!==saved.assetIds.length)) {forget(cid);return;}
    const op={conversationId:cid,controller:new AbortController(),label:'Restoring base image…',name:'',progress:100};
    operation=op;render();
    try{
      const references=multiple?await validateReferences(saved.assetIds,op,saved.referenceRevisions):null;
      const asset=references?references[0].asset:await validate(saved.assetId,op);
      if(!owned(op))return;
      selection={asset,...(references?{references}:{}),conversationId:cid,selectionId:++revision};operation=null;render();
    }catch(error){
      if(operation===op){
        operation=null;
        if(multiple)restoreFailure='Your previous reference photos could not be restored. Review them again or remove the unavailable references before sending.';
        else forget(cid);
        render();message(multiple?restoreFailure:'The previous base image is unavailable. Choose it again to continue.');
      }
    }
  }
  upload.addEventListener('click',()=>{if(available()&&!operation)file.click();else message('Finish the current Chat action before attaching an image.');});
  file.addEventListener('change',()=>void uploadFile(file.files?.[0]));
  window.addEventListener('stonefellow:chat-context-changing',()=>{if(offeredImage)retireOffer(offeredImage.viewToken);clear();restoreKey='';message('');referenceMessage('');});
  for(const name of ['vp3:participant-selection-changed','vp3:participant-task-context']){
    window.addEventListener(name,()=>{if(offeredImage)retireOffer(offeredImage.viewToken);clear(true);restoreKey='';message('');referenceMessage('');});
  }
  window.addEventListener('vp3:chat-context-ready',()=>{if(selection&&selection.conversationId!==currentId())clear();void restore();});
  window.addEventListener('pagehide',()=>operation?.controller.abort(),{once:true});
  window.VP3ImageComposer=Object.freeze({
    attachAsset:attachLibraryImage,
    attachReferences,
    hasSelection:()=>Boolean(selection||operation||restoreFailure),
    selectedReferences:()=>selectedPhotos().map(asset=>({...asset})),
    async attachCanvasImage(value){
      if(sourceSelection())return false;
      if(!available()||operation||!value?.target||typeof value.label!=='string'||typeof value.title!=='string')return false;
      const asset=safeAsset(value.asset);if(!asset)return false;
      const op={kind:'selection',conversationId:currentId(),controller:new AbortController()};operation=op;render();
      try{
        const checked=await validate(asset.id,op);if(!owned(op)||!available())return false;
        selection={asset:checked,conversationId:op.conversationId,selectionId:++revision,canvasTarget:{...value.target},canvasLabel:value.title+' · '+value.label};
        operation=null;remember();render();referenceMessage('App image attached. Describe the edit in Chat. Your draft is kept.');input.focus({preventScroll:true});return true;
      }catch(error){if(operation===op)referenceMessage(error.message);return false;}
      finally{if(operation===op){operation=null;render();}}
    },
    offerImage(asset,{conversationId,agentId,ownerKey,viewToken,index=0,count=1,isCurrent}={}){
      if(!viewToken||typeof isCurrent!=='function'||!identity()||conversationId!==currentId()||agentId!==agent
        ||String(ownerKey)!==owner||!Number.isInteger(index)||!Number.isInteger(count)||count<1||count>12||index<0||index>=count)return false;
      const photo=safeAsset(asset);
      if(!photo||!['image/jpeg','image/png','image/webp'].includes(photo.mime_type)){
        if(retireOffer(viewToken))render();return false;
      }
      try{if(isCurrent()!==true)return false;}catch{return false;}
      if(offeredImage?.viewToken===viewToken&&offeredImage.asset.id===photo.id&&currentOffer(offeredImage))return true;
      if(offeredImage)retireOffer(offeredImage.viewToken);
      offeredImage={asset:photo,conversationId,agentId,ownerKey:String(ownerKey),viewToken,index,count,isCurrent};
      referenceMessage('');render();return true;
    },
    clearImageOffer(viewToken){if(retireOffer(viewToken))render();},
    requestContext(cid){
      if(restoreFailure)throw new Error(restoreFailure);
      if(operation)throw new Error('Wait for the base image to finish attaching before sending your prompt.');
      if(!selection)return null;
      if(sourceSelection())throw new Error('Use photo references and email sources in separate reviewed requests.');
      if(window.VP3ParticipantContinuity?.selectedContext?.()){
        clear(true);throw new Error('Use your private owner Chat for this base image.');
      }
      if(!identity()||selection.conversationId!==cid){clear();throw new Error('The image attachment belongs to a different Chat. Choose it again.');}
      if(selection.references)return {assetIds:selection.references.map(item=>item.asset.id),referenceRevisions:selection.references.map(item=>item.revision),conversationId:cid,selectionId:selection.selectionId};
      return {assetId:selection.asset.id,conversationId:cid,selectionId:selection.selectionId,...(selection.canvasTarget?{canvasTarget:{...selection.canvasTarget}}:{})};
    },
    consume(result,reference){
      if(!reference||!selection||reference.selectionId!==selection.selectionId
        ||(selection.references?JSON.stringify(reference.assetIds)!==JSON.stringify(selection.references.map(item=>item.asset.id))
          ||JSON.stringify(reference.referenceRevisions)!==JSON.stringify(selection.references.map(item=>item.revision)):reference.assetId!==selection.asset.id)
        ||Number(result?.conversation_id)!==reference.conversationId||Number(result?.agent_id)!==agent||!identity())return;
      const receipt=result.tool_receipt;
      if(receipt?.contract==='vp3.tool-receipt.v1'&&receipt.capability==='images.generate'
        &&receipt.operation==='queue'&&receipt.status==='completed'
        &&Number.isSafeInteger(receipt.record_id)&&receipt.record_id>0
        &&Array.isArray(result.canvas_media?.generation_ids)&&result.canvas_media.generation_ids.length===1
        &&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(result.canvas_media.generation_ids[0])){
        clear(true);message('');
      }
    },
    async stagePrompt(prompt,{count=1,referenceAssetId=0,referenceAssetIds=[],referenceRevisions=null,conversationId=currentId()}={}){
      if(typeof prompt!=='string'||!prompt.trim()||prompt.length>4000||!Number.isInteger(count)||count<1||count>4
        ||!Number.isSafeInteger(referenceAssetId)||referenceAssetId<0||conversationId!==currentId()
        ||!available()||operation||selection||sourceSelection()||!Array.isArray(referenceAssetIds)||referenceAssetIds.length>4
        ||referenceAssetIds.length&&referenceAssetId>0)return false;
      const text='Generate '+count+' '+(count===1?'image':'images')+': '+prompt.trim();
      if(input.value.trim()&&input.value!==text)return false;
      let asset=null,references=null;
      if(referenceAssetId||referenceAssetIds.length){
        const op={conversationId,controller:new AbortController(),label:'Attaching base image…',name:'',progress:100};
        operation=op;render();
        try{
          if(referenceAssetIds.length){references=await validateReferences(referenceAssetIds,op,referenceRevisions);asset=references[0].asset;}
          else asset=await validate(referenceAssetId,op);
        }
        catch(error){if(operation===op){operation=null;render();message(error.message);}return false;}
        if(!owned(op))return false;
        operation=null;render();
      }
      if(!available()||currentId()!==conversationId||!runtime()?.stageSpecialistPrompt?.(text,conversationId))return false;
      if(asset){selection={asset,...(references?{references}:{}),conversationId,selectionId:++revision};remember();referenceMessage('');render();}
      return true;
    }
  });
  void restore();
})();
