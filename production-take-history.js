(() => {
  'use strict';
  const element=(tag,text)=>{
    const n=document.createElement(tag);
    if (text) n.textContent=text;
    return n;
  };
  function open({request,signal,editable,onClose}) {
    if (signal.aborted) return;
    const dialog=element('dialog');
    dialog.className='vp3-take-history';
    dialog.setAttribute('aria-label','Take history');
    const list=element('ol'), status=element('p'), header=element('header');
    status.setAttribute('role','status');
    let state=null, busy=false, preview=null, closed=false;
    function button(label,action) {
      const b=element('button',label); b.type='button'; b.onclick=action; return b;
    }
    function stopPreview() {
      if (!preview) return;
      if (preview.tagName==='VIDEO') { preview.pause();preview.removeAttribute('src');preview.load(); }
      preview.remove();preview=null;
    }
    function close() {
      if (closed) return;
      closed=true;
      stopPreview();
      signal.removeEventListener('abort',close);
      if (dialog.open) dialog.close();
      dialog.remove();
      if (!signal.aborted) onClose(state?.approved_asset);
    }
    const back=button('Back to shot',close);
    const refresh=button('Refresh history',()=>load());
    header.append(element('h3','Take history'),back);
    dialog.append(header,status,list,refresh);
    function play(take,name,host) {
      stopPreview();
      const url=new URL(take.media_url,location.href);
      if (url.origin!==location.origin) return;
      const media=element(take.media_type==='photo'?'img':'video');
      media.setAttribute('aria-label',name);
      if (media.tagName==='IMG') media.alt=name;
      else { media.controls=true;media.playsInline=true;media.preload='none'; }
      media.onerror=()=>{ if (preview===media) status.textContent='This browser could not open the saved media.'; };
      preview=media; host.append(media); media.src=url.href;
      if (media.tagName==='VIDEO') media.play().catch(()=>{if(preview===media)status.textContent='Press play to view the saved video.';});
    }
    function render() {
      stopPreview();list.replaceChildren();
      state.takes.forEach((take,index)=>{
        const name=take.original?'Original take':'Pickup '+index;
        const row=element('li'), heading=element('strong',name);
        row.setAttribute('aria-label',name);row.append(heading);
        if (take.asset_id===state.approved_asset) row.append(element('span','Currently approved'));
        const epoch=take.recorded_epoch || take.saved_epoch;
        if (epoch>0) {
          const date=new Date(epoch*1000), time=element('time',(take.recorded_epoch?'Recorded ':'Saved ')+date.toLocaleString());
          time.dateTime=date.toISOString();
          if (take.duration_ms>0) {
            const seconds=Math.round(take.duration_ms/1000);
            time.append(' · '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0'));
          }
          row.append(time);
        }
        if (take.media_url) {
          row.append(button(take.media_type==='photo'?'View photo':'Play take',()=>play(take,name,row)));
          if (editable && take.asset_id!==state.approved_asset) row.append(button('Use this take',()=>load(take.asset_id)));
        } else row.append(element('p','Media unavailable'));
        list.append(row);
      });
    }
    async function load(asset) {
      if (closed||busy) return;
      busy=true; refresh.disabled=back.disabled=true;
      list.inert=true;status.textContent=asset?'Updating approved take…':'Loading take history…';
      try {
        state=await request(asset?'shot_history_select':'shot_history_read',asset?{
          asset_id:asset,expected_asset:state.approved_asset,expected_revision:state.revision
        }:{},signal);
        if (closed)return;
        render();
        status.textContent=asset?'Approved take updated.':'';
      } catch (error) {
        if (!closed) status.textContent=error.message;
      } finally {
        busy=false;list.inert=false;refresh.disabled=back.disabled=false;
      }
    }
    dialog.oncancel=event=>{event.preventDefault();if(!busy)close();};
    dialog.onclose=close;
    signal.addEventListener('abort',close,{once:true});
    document.body.append(dialog);dialog.showModal();void load();
  }
  window.VP3TakeHistory=Object.freeze({open});
})();
