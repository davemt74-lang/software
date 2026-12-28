'use strict';

window.VP3PhoneChatVideo = function (scenes) {
  const el = key => document.getElementById('clip-' + key);
  const dialog = el('review');
  if (!dialog) return null;
  const endpoint = new URL(document.getElementById('phone-location').dataset.endpoint,location.href);
  if (endpoint.origin !== location.origin) return null;
  endpoint.searchParams.set('media_submit','1');
  const chunkSize = 512 * 1024;
  let device = null, online = false, source = null, session = null;
  let capture = null, take = null, upload = null, microphone = null, micPending = false;
  const maxBytes = () => Math.min(32 * 1024 * 1024, device?.editor_access?.video_max_bytes ?? 32 * 1024 * 1024);
  const approved = () => device?.status === 'approved';
  const maySend = () => approved() && online && device.editor_access?.enabled && take && !take.sent
    && take.file.size <= maxBytes() && (!take.attempt || take.attempt.revision === device.editor_access.revision);
  const stopTracks = tracks => tracks.forEach(track => track.stop());

  function render() {
    el('attach').disabled = !approved() || !!capture;
    el('controls').hidden = !(source || capture || take?.session);
    const label = capture ? 'Stop recording' : take ? 'Review video' : 'Record';
    el('record').textContent = label;
    el('record').setAttribute('aria-label', capture || take ? label : 'Record this stream');
    el('record').dataset.state = capture ? 'recording' : take ? 'review' : 'ready';
    if (el('controls').hidden) el('camera-status').textContent = '';
    el('record').disabled = !capture && !take && (micPending || !(source && window.MediaRecorder && approved()));
    el('send').disabled = !maySend() || !!upload;
    el('caption').disabled = !!take?.attempt;
    el('discard').disabled = !!upload;
    el('discard').textContent = take?.sent ? 'Done' : 'Discard';
    if (!upload && take) {
      el('status').textContent = take.sent ? 'Sent to private Agent Chat.' :
        (take.attempt && take.attempt.revision !== device?.editor_access?.revision ? 'Upload permission changed. Save a copy and attach it again to send.' : '') || take.message || (!device?.editor_access?.enabled ? 'The owner can enable Editor uploads for this phone to allow sending.' :
        take.file.size > maxBytes() ? 'Video exceeds the upload limit. You can save a copy to this phone.' :
        !online ? 'Reconnect to send this video.' : 'Sending shares this video with private Agent Chat. Agent Eyes will analyze a few frames.');
    }
  }
  function review() {
    if (take && !document.hidden && !dialog.open) dialog.showModal();
  }
  function clear() {
    upload?.abort();
    upload = null;
    if (dialog.open) dialog.close();
    if (take) URL.revokeObjectURL(take.url);
    take = null;
    el('camera-status').textContent = '';
    el('preview').removeAttribute('src');
    el('preview').load();
    el('save').removeAttribute('href');
    el('caption').value = '';
    el('file').value = '';
    render();
  }
  function choose(file, mime, fromSession = null) {
    const url = URL.createObjectURL(file);
    take = {file, mime, url, session:fromSession, id:crypto.randomUUID().replaceAll('-','')};
    el('preview').dataset.agentEyesRegion = 'upload';
    el('preview').dataset.sceneSource = take.id;
    el('preview').src = url;
    el('save').href = url;
    el('save').download = file.name;
    review();
    render();
  }
  function stopCapture() {
    if (!capture) return;
    if (capture.recorder && capture.recorder.state !== 'inactive') capture.recorder.stop();
    else if (!capture.recorder) { stopTracks(capture.tracks); capture = null; render(); }
  }
  async function record() {
    if (capture) { stopCapture(); return; }
    if (take) { review(); return; }
    const video = source?.getVideoTracks()[0];
    if (!approved() || !session || !video || video.readyState !== 'live' || document.hidden) return;
    const item = {tracks:[], session, chunks:[], size:0};
    capture = item;
    render();
    try {
      item.tracks.push(video.clone());
      if (microphone?.readyState==='live' && el('mic').checked) {
        // A recorder can stop its own clone without silencing a live viewer.
        item.audio = microphone.clone();
        item.tracks.push(item.audio);
      }
      const mimeType = ['video/mp4','video/webm;codecs=vp8,opus','video/webm'].find(type => MediaRecorder.isTypeSupported(type));
      if (!mimeType) throw Error('Recording is unavailable in this browser.');
      const recorder = new MediaRecorder(new MediaStream(item.tracks),{mimeType,videoBitsPerSecond:2000000});
      item.recorder = recorder;
      recorder.ondataavailable = ({data}) => {
        if (!data.size) return;
        item.chunks.push(data);
        item.size += data.size;
        if (item.size >= maxBytes() - chunkSize && recorder.state === 'recording') recorder.stop();
      };
      recorder.onstop = () => {
        stopTracks(item.tracks);
        if (capture !== item) return;
        capture = null;
        const mime = recorder.mimeType.split(';')[0];
        if (item.size && !item.failed) {
          const name = 'Phone recording ' + new Date().toISOString().replace(/[:.]/g,'-') + (mime === 'video/mp4' ? '.mp4' : '.webm');
          choose(new File(item.chunks,name,{type:mime}),mime,item.session);
          el('camera-status').textContent = 'Recording stopped.';
        } else el('camera-status').textContent = 'The recording could not be saved. Try again.';
        render();
      };
      recorder.onerror = () => { item.failed = true; stopCapture(); };
      recorder.start(1000);
      el('camera-status').textContent = item.audio ? 'Recording with microphone audio.' : 'Recording video without audio.';
    } catch (error) {
      stopTracks(item.tracks);
      if (capture !== item) return;
      capture = null;
      el('camera-status').textContent = error.name === 'NotAllowedError'
        ? 'Microphone access was denied. Turn off microphone audio to record silently.' : error.message;
      render();
    }
  }
  async function send() {
    if (!maySend() || upload) return;
    const item = take;
    item.attempt ??= {caption:el('caption').value.trim(),revision:device.editor_access.revision};
    const sending = new AbortController();
    upload = sending;
    render();
    try {
      let index = 0;
      const total = Math.ceil(item.file.size / chunkSize);
      while (index < total) {
        const form = new FormData();
        const fields = {action:'media_submit_chunk',device_id:device.id,generation:device.generation,
          submission_id:item.id,editor_revision:item.attempt.revision,index,total_bytes:item.file.size,
          mime_type:item.mime,title:item.file.name,chat_caption:item.attempt.caption};
        if (item.session) fields.camera_session = item.session;
        for (const [key,value] of Object.entries(fields)) form.append(key,value);
        form.append('chunk',item.file.slice(index * chunkSize,(index + 1) * chunkSize),'chunk');
        el('status').textContent = 'Sending video · ' + Math.floor(100 * index / total) + '%';
        const timer = setTimeout(() => sending.abort(),45000);
        let reply, result;
        try {
          reply = await fetch(endpoint,{method:'POST',body:form,credentials:'same-origin',redirect:'error',
            headers:{'X-VP3-Phone':'1'},signal:sending.signal});
          result = await reply.json();
        } finally { clearTimeout(timer); }
        if (take !== item) return;
        if (!reply.ok || !result.ok) throw Error(result.error || 'Could not send video.');
        if (!Number.isInteger(result.next_index) || result.next_index <= index || result.next_index > total
            || (result.next_index === total) !== (result.submitted === true)) throw Error('Could not confirm delivery.');
        index = result.next_index;
      }
      item.sent = true;
      void scenes?.uploaded(item.id,item.file);
    } catch (error) {
      item.message = (error.name === 'AbortError' ? 'Upload interrupted.' : error.message) + ' Tap Send to Chat to retry.';
    } finally {
      if (upload === sending) { upload = null; render(); }
    }
  }
  el('attach').onclick = () => { if (take) review(); else if (!capture && approved()) el('file').click(); };
  el('file').onchange = () => {
    const file = el('file').files[0];
    if (!file || take || capture || !approved()) return;
    const types = {mp4:'video/mp4',mov:'video/quicktime',webm:'video/webm'};
    const mime = file.type || types[file.name.split('.').pop().toLowerCase()];
    if (!Object.values(types).includes(mime) || !file.size) {
      const status = document.getElementById('phone-chat-status');
      status.hidden = false;
      status.textContent = 'Choose a nonempty MP4, MOV or WebM video.';
      el('file').value = '';
      return;
    }
    choose(file,mime);
  };
  el('record').onclick = record;
  el('discard').onclick = clear;
  el('send').onclick = send;
  dialog.addEventListener('close',() => el('preview').pause());
  document.addEventListener('visibilitychange',() => { if (document.hidden) stopCapture(); });
  return {
    isActive:() => !!capture,
    sync(current,stream,micTrack=null,waiting=false) {
      const next = stream && current?.session_id;
      scenes?.sync(next,stream);
      if (capture && (stream !== source || next !== session)) stopCapture();
      if (capture && microphone!==micTrack) {
        if (capture.audio) {
          capture.audio.enabled=false;
          capture.audio.stop();
          capture.audio=null;
        }
        el('camera-status').textContent = micTrack ? 'Mic is live. Start a new recording to include audio.' : 'Recording video without audio.';
      }
      microphone = micTrack;
      micPending = waiting;
      source = stream;
      session = next;
      render();
    },
    bind(next,available) {
      if (device?.id !== next?.id || device?.generation !== next?.generation || device?.local_media_scope !== next?.local_media_scope
          || (approved() && next?.status !== 'approved')) {
        const old = capture;
        stopCapture();
        capture = null;
        if (old) stopTracks(old.tracks);
        clear();
        if(el('mic').checked) {
          el('mic').checked = false;
          el('mic').dispatchEvent(new Event('change'));
        }
        el('camera-status').textContent = '';
      }
      device = next;
      online = available;
      render();
    }
  };
};
