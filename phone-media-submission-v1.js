'use strict';

window.VP3PhoneMediaSubmissionV1 = function ({beforeCapture} = {}) {
  const by = key => document.getElementById('phone-media-' + key);
  const panel = by('submit');
  if (!panel) return null;
  const endpoint = new URL(document.getElementById('phone-location').dataset.endpoint, location.href);
  if (endpoint.origin !== location.origin) return null;
  endpoint.searchParams.set('media_submit','1');
  let device = null, allowed = false, take = null, busy = false, controller = null, message = '';
  const chunkBytes = 512 * 1024;
  const accepted = ['image/jpeg','image/png','image/webp','video/mp4','video/webm','video/quicktime'];
  const ready = () => allowed && device?.status === 'approved' && device.editor_access?.enabled === true && !document.hidden && navigator.onLine !== false;

  function render() {
    panel.hidden = !device || device.editor_access?.enabled !== true;
    for (const action of ['photo','record','choose']) by(action).disabled = !ready() || busy;
    by('review').hidden = !take;
    by('image').hidden = !take || !take.mime.startsWith('image/');
    by('video').hidden = !take || !take.mime.startsWith('video/');
    by('send').disabled = !take || !ready() || busy || take.sent;
    by('send').textContent = take?.sent ? 'Submitted' : 'Submit to owner';
    by('discard').disabled = busy;
    by('progress').hidden = !busy;
    const photoLimit=Math.floor((device?.editor_access?.photo_max_bytes??25*1024*1024)/1024/1024);
    const videoLimit=Math.floor((device?.editor_access?.video_max_bytes??32*1024*1024)/1024/1024);
    by('status').textContent = message || (allowed?`Photos up to ${photoLimit} MB; videos up to ${videoLimit} MB. Nothing is sent until you tap Submit.`:'Reconnect this phone before submitting media.');
  }
  function clear() {
    controller?.abort(); controller = null; busy = false;
    by('video').pause(); by('video').removeAttribute('src'); by('video').load();
    by('image').removeAttribute('src');
    if (take) {
      URL.revokeObjectURL(take.url);
      if (take.attempted && !take.sent) {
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
    const max = mime.startsWith('image/') ? device.editor_access.photo_max_bytes??25*1024*1024 : device.editor_access.video_max_bytes??32*1024*1024;
    if (!file.size || file.size > max) { message=`Choose a nonempty file up to ${max/1024/1024} MB. Your file has not been sent.`; render(); return; }
    clear();
    take = {file,mime,url:URL.createObjectURL(file),id:crypto.randomUUID().replaceAll('-',''),deviceId:device.id,generation:device.generation,editorRevision:device.editor_access.revision,sent:false};
    by('name').textContent=file.name + ' · ' + (file.size/1024/1024).toFixed(1) + ' MB';
    by(mime.startsWith('image/') ? 'image' : 'video').src=take.url;
    message='Review your media, then tap Submit to owner. The file stays on this phone until you submit.';
    render();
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
  by('discard').addEventListener('click',()=>{if(busy)return;clear();message='Media discarded from this page.';render();});
  by('send').addEventListener('click',async()=>{
    const item=take;
    if (!item || !ready() || busy || item.sent || item.deviceId!==device.id || item.generation!==device.generation || item.editorRevision!==device.editor_access.revision) return;
    if (!item.attempted) {const duration=by('video').duration;item.duration=Number.isFinite(duration)&&duration>0&&duration<=86400&&item.mime.startsWith('video/')?duration:0;}
    item.attempted=true;busy=true;controller=new AbortController();const upload=controller;
    const count=Math.ceil(item.file.size/chunkBytes);
    message='Submitting media…';by('progress').value=0;render();
    try {
      for (let index=0;index<count;) {
        if (take!==item || !ready() || item.deviceId!==device.id || item.generation!==device.generation || item.editorRevision!==device.editor_access.revision) throw Error('Phone connection or Editor permission changed. Reselect the file before submitting.');
        const form=new FormData();
        const fields={action:'media_submit_chunk',device_id:item.deviceId,generation:String(item.generation),submission_id:item.id,
          index:String(index),total_bytes:String(item.file.size),mime_type:item.mime,title:item.file.name,duration_seconds:String(item.duration),editor_revision:String(item.editorRevision)};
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
      }
      if (take!==item) return;
      item.sent=true;
      message='Submitted to the owner’s private media library and Chat. Their editor does not need to be open for this file to be saved.';
    } catch (error) {
      if (take===item) message=(error.name==='AbortError'?'The upload timed out.':error.message)+' Your file is still here. Tap Submit to retry.';
    } finally {
      if (controller===upload) {controller=null;busy=false;render();}
    }
  });
  window.addEventListener('pagehide',()=>{controller?.abort();});
  return {bind(next,enabled) {
    if (device?.id!==next?.id || device?.generation!==next?.generation || device?.editor_access?.revision!==next?.editor_access?.revision || device?.editor_access?.enabled!==next?.editor_access?.enabled) {clear();message='';}
    device=next?.status==='approved'?{id:next.id,status:next.status,generation:next.generation,editor_access:{...next.editor_access}}:null;
    allowed=enabled;render();
  }};
};
