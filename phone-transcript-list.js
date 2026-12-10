'use strict';
window.VP3PhoneTranscriptList = (panel, request) => {
  if (!panel) return;
  const status=panel.querySelector('[data-status]'), sessions=panel.querySelector('[data-sessions]');
  let device, open=false, revision=0;
  async function refresh() {
    const version=++revision;
    sessions.replaceChildren();
    if (!open || !device) return;
    status.textContent='Loading assigned transcripts…';
    try {
      const result=await request('transcript_list',{device_id:device});
      if(version!==revision)return;
      status.textContent=result.sessions.length?'Choose a transcript to open the recorder.':'Your account owner can assign a transcript in Phone Tracking.';
      for(const item of result.sessions){
        const link=document.createElement('a'),url=new URL('phone-transcribe.php',location.href);
        url.searchParams.set('device',device);
        url.searchParams.set('session',item.id);
        link.href=url.href;
        link.textContent=item.title;
        sessions.append(link);
      }
    } catch { if(version===revision)status.textContent='Could not load this phone’s transcriptions. Refresh to try again.'; }
  }
  panel.querySelector('[data-refresh]').addEventListener('click',refresh);
  return {bind(id){if(id!==device){device=id;void refresh();}},visible(value){open=value;void refresh();}};
};
