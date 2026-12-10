'use strict';

window.VP3PhoneMediaSubmissionV1 = function ({beforeCapture,scenes} = {}) {
  const by = key => document.getElementById('phone-media-' + key);
  const panel = by('submit');
  if (!panel) return null;
  const endpoint = new URL(document.getElementById('phone-location').dataset.endpoint, location.href);
  if (endpoint.origin !== location.origin) return null;
  endpoint.searchParams.set('media_submit','1');
  let device = null, allowed = false, take = null, busy = false, controller = null, message = '', retake = null, assignment = null;
  const chunkBytes = 512 * 1024;
  const accepted = ['image/jpeg','image/png','image/webp','video/mp4','video/webm','video/quicktime'];
  const drafts=window.VP3PhoneDraftPanelV1?.({host:document.getElementById('phone-media-drafts'),kind:'editor',restore:restoreDraft,onDiscard:discardDraft,canDiscard:row=>row.id!==take?.id||!busy,
    canRestore:row=>ready()&&!busy&&row.deviceId===device?.id&&row.generation===device?.generation&&row.editorRevision===device?.editor_access?.revision});
  const ready = () => allowed && device?.status === 'approved' && device.editor_access?.enabled === true && !document.hidden && navigator.onLine !== false;

  function render() {
    panel.hidden = !device || device.editor_access?.enabled !== true;
    for (const action of ['photo','record','choose']) by(action).disabled = !ready() || busy || !!take?.assignmentRef&&(!assignment||take.sent);
    if(retake||assignment){by((retake||assignment).media_type==='photo'?'record':'photo').disabled=true;}
    by('review').hidden = !take;
    by('image').hidden = !take || !take.mime.startsWith('image/');
    by('video').hidden = !take || !take.mime.startsWith('video/');
    by('send').disabled = !take || !ready() || busy || take.sent;
    by('send').textContent = take?.sent ? 'Submitted' : 'Submit to owner';
    by('discard').disabled = busy;
    by('progress').hidden = !busy;
    const retakeLabel=by('retake'),leave=by('retake-clear');
    if(retakeLabel){retakeLabel.hidden=!retake&&!take?.retakeRef;retakeLabel.textContent=retake?'Retake for “'+retake.title+'”: '+retake.retake.instructions:take?.retakeRef?'This draft answers the original retake request. Both takes stay saved.':'';}
    if(leave){leave.hidden=!retake;leave.disabled=busy||!!take&&!take.sent;}
    const copy=by('save');if(copy){if(take){copy.href=take.url;copy.download=take.title||take.file.name;}else copy.removeAttribute('href');}
    const assignmentLabel=by('assignment'),assignmentLeave=by('assignment-clear');
    if(assignmentLabel){assignmentLabel.hidden=!assignment&&!take?.assignmentRef;assignmentLabel.textContent=assignment?'Assignment: '+assignment.title+' · '+assignment.instructions:take?.assignmentRef?'This draft answers the original capture assignment.':'';}
    if(assignmentLeave){assignmentLeave.hidden=!assignment&&!take?.assignmentRef;assignmentLeave.disabled=busy||!!take&&!take.sent;}
    const destination=take?.destination||device?.editor_access?.destination;
    const destinationLabel=by('destination');
    if(destinationLabel&&(take?.retakeRef||retake))destinationLabel.textContent='Retake destination: the original file’s project or private library. The owner reviews this new take before any timeline replacement.';
    else if(destinationLabel&&(take?.assignmentRef||assignment))destinationLabel.textContent='Assignment destination: the project chosen by the owner when assigned. Submitted media awaits approval; no timeline is changed.';
    else if(destinationLabel&&take&&!take.destination&&take.routeRevision!==device?.editor_access?.destination?.revision)destinationLabel.textContent='The original destination changed. Submit to the private library for owner review.';
    else if(destinationLabel)destinationLabel.textContent=destination?.project_id>0
      ?`Destination: ${destination.project_title}. ${destination.auto_add?'Automatically add to its saved timeline.':'Project media only; timeline auto-add is off.'}`
      :'Destination: private media library and Chat.';
    const photoLimit=Math.floor((device?.editor_access?.photo_max_bytes??25*1024*1024)/1024/1024);
    const videoLimit=Math.floor((device?.editor_access?.video_max_bytes??32*1024*1024)/1024/1024);
    by('status').textContent = (message || (allowed?`Photos up to ${photoLimit} MB; videos up to ${videoLimit} MB. Agent Eyes samples submitted videos for a private Chat report.`:'Reconnect this phone before submitting media.'))+(take&&!take.sent&&drafts?(take.durable?' Saved on this phone for up to 7 days.':take.saving?' Saving a draft on this phone…':' '+(take.storageError||'This draft has not been saved after closing.')):'');
  }
  function draftRow(item,blob=item.file,stage='Saved on phone') {
    return {id:item.id,deviceId:item.deviceId,generation:item.generation,editorRevision:item.editorRevision,routeRevision:item.routeRevision,
      filename:item.title||item.file.name,mime:item.mime,blob,duration:item.duration||0,attempted:!!item.attempted,stage,...(item.retakeRef?{retakeRef:item.retakeRef}:{} ),...(item.assignmentRef?{assignmentRef:item.assignmentRef,assignmentVersion:item.assignmentVersion}:{})};
  }
  function persist(item,blob=item.file,stage='Saved on phone') {
    if(!drafts)return Promise.resolve();item.saving=true;
    item.persistence=(item.persistence||Promise.resolve()).catch(()=>{}).then(()=>drafts.save(draftRow(item,blob,stage))).then(()=>{item.durable=true;item.storageError='';},error=>{item.durable=false;item.storageError=error.message;}).finally(()=>{item.saving=false;if(take===item)render();});return item.persistence;
  }
  async function progress(item) {
    const target=new URL(endpoint);target.searchParams.delete('media_submit');
    const abort=new AbortController(),timer=setTimeout(()=>abort.abort(),15000);
    try{const response=await fetch(target,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',referrerPolicy:'no-referrer',signal:abort.signal,
      headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'media_submit_status',device_id:item.deviceId,generation:item.generation,
        submission_id:item.id,editor_revision:item.editorRevision,route_revision:item.routeRevision,total_bytes:(item.file||item.blob).size,
        mime_type:item.mime,title:item.title||item.file?.name||item.filename,duration_seconds:item.duration||0,...(item.retakeRef?{retake_request_ref:item.retakeRef}:{}),...(item.assignmentRef?{assignment_ref:item.assignmentRef,assignment_revision:item.assignmentVersion}:{})})});
      const data=await response.json();if(!response.ok||data.ok!==true)throw Error(data.error||'Could not confirm the saved upload.');
      await window.VP3PhoneDraftStoreV1.verifyPrefix(item.file||item.blob,data.next_index,data.chunk_hashes,chunkBytes);return data;
    }finally{clearTimeout(timer);}
  }
  function received(item,data) {
    if (!item.sent && item.mime?.startsWith('video/')) void scenes?.uploaded(item.id,item.file);
    item.sent=true;item.routing=data.routing;
    message='Received by the owner’s private media library and Chat.';
    if(item.routing?.state==='timeline_added')message=`Submitted and added to “${item.routing.project_title}”. The saved timeline was updated even if the editor was closed.`;
    else if(item.routing?.state==='project_media')message=`Submitted to “${item.routing.project_title}” and Chat. Timeline auto-add is off.`;
    else if(item.routing?.state==='needs_review')message='Submitted to the private library and Chat. Project placement needs the owner’s review; nothing was added to a different timeline.';
    else message='Submitted to the owner’s private media library and Chat. Their editor does not need to be open for this file to be saved.';
    const stage=item.routing?.state==='timeline_added'?'Added to saved project':item.routing?.state==='project_media'?'Received in project media':item.routing?.state==='needs_review'?'Received — placement needs review':'Received by owner';
    void persist(item,null,stage);
    window.dispatchEvent(new CustomEvent('vp3:phone-media-submitted'));
  }
  async function restoreDraft(row,current) {
    if(!ready()||busy||row.deviceId!==device.id||row.generation!==device.generation||row.editorRevision!==device.editor_access.revision)throw Error('This draft’s permissions changed. Save a copy or discard it.');
    const data=await progress(row);if(!current()||row.deviceId!==device?.id||row.generation!==device?.generation)return;
    clear();retake=null;assignment=null;take={...row,file:new File([row.blob],row.filename,{type:row.mime}),url:URL.createObjectURL(row.blob),durable:true,sent:false};
    by('name').textContent=row.filename+' · '+(row.blob.size/1024/1024).toFixed(1)+' MB';by(row.mime.startsWith('image/')?'image':'video').src=take.url;
    if(data.submitted)received(take,data);else message=data.destination_changed?'The original destination changed. Review this file; submitting saves it to the library for owner review.':'Draft restored. Review it, then tap Submit to owner to resume.';
    render();document.getElementById('phone-tab-editor')?.click();
  }
  async function discardDraft(row){
    if(take?.id===row.id){await take.persistence;clear(true);message='Saved draft discarded from this phone.';render();return;}
    if(row.attempted&&row.blob&&row.deviceId===device?.id&&row.generation===device?.generation){
      const target=new URL(endpoint);target.searchParams.delete('media_submit');const stop=new AbortController(),timer=setTimeout(()=>stop.abort(),5000);
      try{await fetch(target,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:stop.signal,headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
        body:JSON.stringify({action:'media_submit_discard',device_id:row.deviceId,generation:row.generation,submission_id:row.id})});}catch{}finally{clearTimeout(timer);}
    }
  }
  function clear(discard=false) {
    controller?.abort(); controller = null; busy = false;
    by('video').pause(); by('video').removeAttribute('src'); by('video').load();
    by('image').removeAttribute('src');
    if (take) {
      URL.revokeObjectURL(take.url);
      if(discard&&drafts){const item=take;void (item.persistence||Promise.resolve()).then(()=>drafts.remove(item)).catch(()=>{});}
      if (discard && take.attempted && !take.sent) {
        const item=take,target=new URL(endpoint);target.searchParams.delete('media_submit');
        const stop=new AbortController(),timer=setTimeout(()=>stop.abort(),5000);
        void fetch(target,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',referrerPolicy:'no-referrer',signal:stop.signal,
          headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'media_submit_discard',device_id:item.deviceId,generation:item.generation,submission_id:item.id})}).catch(()=>{}).finally(()=>clearTimeout(timer));
      }
    }
    take = null;
  }
  function select(file) {
    if (!file || !ready() || busy) return;
    let mime = String(file.type || '').split(';')[0].toLowerCase();
    if (mime === 'video/x-m4v') mime = 'video/mp4';
    if (!mime) mime = ({jpg:'image/jpeg',jpeg:'image/jpeg',png:'image/png',webp:'image/webp',mp4:'video/mp4',m4v:'video/mp4',mov:'video/quicktime',webm:'video/webm'})[file.name.split('.').pop().toLowerCase()] || '';
    if (!accepted.includes(mime)) { message='Choose a JPEG, PNG, WebP, MP4, MOV or WebM file. For HEIC photos, export a JPEG first.'; render(); return; }
    if(assignment&&(mime.startsWith('image/')?'photo':'video')!==assignment.media_type){message='Choose a '+assignment.media_type+' for this capture assignment.';render();return;}
    if(retake&&(mime.startsWith('image/')?'photo':'video')!==retake.media_type){message='Choose a '+retake.media_type+' for this retake request.';render();return;}
    const max = mime.startsWith('image/') ? device.editor_access.photo_max_bytes??25*1024*1024 : device.editor_access.video_max_bytes??32*1024*1024;
    if (!file.size || file.size > max) { message=`Choose a nonempty file up to ${max/1024/1024} MB. Your file has not been sent.`; render(); return; }
    clear();
    take = {file,mime,title:Array.from(file.name).slice(0,190).map(c=>c.length===1&&/^[\uD800-\uDFFF]$/.test(c)?'\uFFFD':c).join('').trim()||'Phone media',url:URL.createObjectURL(file),id:crypto.randomUUID().replaceAll('-',''),deviceId:device.id,generation:device.generation,editorRevision:device.editor_access.revision,
      destination:{...device.editor_access.destination},routeRevision:device.editor_access.destination?.revision||0,sent:false,...(retake?{retakeRef:retake.retake.request_ref}:{}),...(assignment?{assignmentRef:assignment.id,assignmentVersion:assignment.assignment_revision}:{})};
    by('name').textContent=file.name + ' · ' + (file.size/1024/1024).toFixed(1) + ' MB';
    by(mime.startsWith('image/') ? 'image' : 'video').src=take.url;
    message='Review your media, then tap Submit to owner. The file stays on this phone until you submit.';
    render();void persist(take);
  }
  for (const action of ['photo','record','choose']) {
    const input=by(action+'-input');
    by(action).addEventListener('click',()=>{
      if (!ready() || busy) return;
      if (beforeCapture?.() === false) {message='Stop the current recording before capturing or choosing media.';render();return;}
      input.click();
    });
    input.addEventListener('change',()=>{select(input.files?.[0]);input.value='';});
  }
  by('discard').addEventListener('click',()=>{if(busy)return;clear(true);message='Saved draft discarded from this phone.';render();});
  by('assignment-clear')?.addEventListener('click',()=>{if(busy||take&&!take.sent)return;clear();assignment=null;message='Choose new media to submit.';render();});
  by('retake-clear')?.addEventListener('click',()=>{if(busy||take&&!take.sent)return;clear();retake=null;message='Choose new media to submit.';render();});
  by('send').addEventListener('click',async()=>{
    const item=take;
    if (!item || !ready() || busy || item.sent || item.deviceId!==device.id || item.generation!==device.generation || item.editorRevision!==device.editor_access.revision) return;
    if (!item.attempted) {const duration=by('video').duration;item.duration=Number.isFinite(duration)&&duration>0&&duration<=86400&&item.mime.startsWith('video/')?duration:0;}
    item.attempted=true;busy=true;controller=new AbortController();const upload=controller;
    const count=Math.ceil(item.file.size/chunkBytes);
    message='Submitting media…';by('progress').value=0;render();
    try {
      await persist(item,item.file,'Uploading — delivery unconfirmed');
      let index=0;
      if(drafts){const saved=await progress(item);if(take!==item||!ready()||upload.signal.aborted)return;
        if(saved.submitted){received(item,saved);return;}
        index=Number(saved.next_index);if(!Number.isInteger(index)||index<0||index>=count)throw Error('Could not confirm upload progress.');}
      for (;index<count;) {
        if (take!==item || !ready() || item.deviceId!==device.id || item.generation!==device.generation || item.editorRevision!==device.editor_access.revision) throw Error('Phone connection or Editor permission changed. Reselect the file before submitting.');
        const form=new FormData();
        const fields={action:'media_submit_chunk',device_id:item.deviceId,generation:String(item.generation),submission_id:item.id,
          index:String(index),total_bytes:String(item.file.size),mime_type:item.mime,title:item.title||item.file.name,duration_seconds:String(item.duration),editor_revision:String(item.editorRevision),route_revision:String(item.routeRevision)};
        if(item.retakeRef)fields.retake_request_ref=item.retakeRef;
        if(item.assignmentRef){fields.assignment_ref=item.assignmentRef;fields.assignment_revision=String(item.assignmentVersion);}
        for (const [key,value] of Object.entries(fields)) form.append(key,value);
        form.append('chunk',item.file.slice(index*chunkBytes,Math.min(item.file.size,(index+1)*chunkBytes)),'chunk.bin');
        const timer=setTimeout(()=>upload.abort(),30000);
        let response,data;
        try {
          response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',referrerPolicy:'no-referrer',
            headers:{'X-VP3-Phone':'1'},body:form,signal:upload.signal});
          data=await response.json();
        } finally {clearTimeout(timer);}
        if (!response.ok || data.ok!==true) throw Error(data.error || 'Could not submit this file.');
        const next=Number(data.next_index);
        if (!Number.isInteger(next) || next<=index || next>count || (next===count && data.submitted!==true)) throw Error('The upload could not be confirmed.');
        index=next;by('progress').value=Math.round(index/count*100);
        if(data.routing)item.routing=data.routing;
      }
      if (take!==item) return;
      received(item,{routing:item.routing});
    } catch (error) {
      if(take===item)void persist(item,item.file,'Delivery unconfirmed — review to resume');
      if (take===item) message=(error.name==='AbortError'?'The upload timed out.':error.message)+' Your file is still here. Tap Submit to retry.';
    } finally {
      if (controller===upload) {controller=null;busy=false;render();void drafts?.refresh();}
    }
  });
  window.addEventListener('pagehide',()=>{controller?.abort();});
  return {reviewSharedPhoto(file){
    if(!ready()||busy||assignment||retake||(take&&!take.sent)||!['image/jpeg','image/png','image/webp'].includes(file.type))return false;
    select(file);return take?.file===file;
  },setAssignment(row){if(!ready()||busy||take&&!take.sent||row?.state!=='accepted'||row.available!==true||!['photo','video'].includes(row.media_type)||!/^[a-f0-9]{32}$/.test(row.id)||!Number.isSafeInteger(row.assignment_revision)||row.assignment_revision<1)return false;clear();retake=null;assignment=row;message='Capture or choose the assigned media. Review it, then tap Submit.';render();return true;},setRetake(review){if(!ready()||busy||take&&!take.sent||review?.state!=='retake_requested'||review.retake?.state!=='pending'||!['photo','video'].includes(review.media_type)||!/^[a-f0-9]{32}$/.test(review.retake.request_ref))return false;
    clear();assignment=null;retake=review;message='Capture or choose the new take. Review it, then tap Submit to owner.';render();return true;},bind(next,enabled) {
    if (device?.id!==next?.id || device?.generation!==next?.generation || device?.editor_access?.revision!==next?.editor_access?.revision || device?.editor_access?.enabled!==next?.editor_access?.enabled) {clear();retake=null;assignment=null;message='';}
    if(take&&!take.sent&&!take.retakeRef&&!take.assignmentRef&&next?.editor_access?.destination?.revision!==undefined&&take.routeRevision!==next.editor_access.destination.revision)
      message='The owner changed the destination after you selected this file. You can submit it to the library for review, or choose the file again to use the new destination.';
    device=next?.status==='approved'?{id:next.id,status:next.status,generation:next.generation,editor_access:{...next.editor_access}}:null;
    allowed=enabled;drafts?.bind(next,enabled&&next?.editor_access?.enabled===true,`${next?.editor_access?.revision}/${next?.editor_access?.destination?.revision}`);render();
  }};
};
