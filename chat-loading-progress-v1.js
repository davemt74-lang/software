(() => {
  'use strict';
  const cfg=window.VP3_ORB_CONFIG;
  if(!cfg||window.VP3ChatLoadingProgressV1)return;
  const owner=String(cfg.ownerKey||''),binding=String(cfg.workingAttentionBinding||'');
  if(!/^[1-9][0-9]*$/.test(owner)||!binding)return;
  let disposed=false,root=null,meter=null,label=null,accessible=null,lastState='',timer=0;
  function source() {
    if(disposed||String(window.VP3_ORB_CONFIG?.ownerKey)!==owner||String(window.VP3_ORB_CONFIG?.workingAttentionBinding)!==binding)return null;
    let target=window;
    const panel=document.getElementById('vp3AgentChatPopup');
    const frame=panel&&!panel.hidden?panel.querySelector('iframe'):null;
    if(frame){
      try{if(new URL(frame.src,location.href).origin!==location.origin)return null;target=frame.contentWindow;
        const opened=Number(frame.dataset.openedAt);
        if(opened>0&&!target.STONEFELLOW_CHAT)return {state:'loading',phase:'document',startedAt:opened};}catch{return null;}
    }
    try {
      const chat=target.STONEFELLOW_CHAT;
      if(String(chat?.userId)!==owner||String(chat?.workingAttentionBinding||'')!==binding)return null;
      const diagnostics=target.VP3ChatConnectionDiagnosticsV1;
      return diagnostics?.historyProgress ? diagnostics.historyProgress() : diagnostics?.snapshot()?.history||null;
    }catch{return null;}
  }
  function paint() {
    const current=document.querySelector('.vp3-orb-root');if(!current)return;
    if(root!==current){
      root=current;meter=document.createElement('span');meter.className='vp3-orb-chat-progress';meter.hidden=true;
      meter.innerHTML='<svg viewBox="0 0 72 72" aria-hidden="true"><circle class="vp3-chat-progress-track" cx="36" cy="36" r="31"/><circle class="vp3-chat-progress-ring" cx="36" cy="36" r="31"/></svg><span data-chat-load-seconds aria-hidden="true"></span>';
      meter.setAttribute('aria-hidden','true');
      root.querySelector('.vp3-orb-ball')?.append(meter);
      label=document.createElement('span');label.className='vp3-orb-chat-progress-label';label.hidden=true;label.setAttribute('role','status');root.querySelector('.vp3-orb-state')?.append(label);
      accessible=document.createElement('span');accessible.className='vp3-orb-chat-progress-accessible';accessible.setAttribute('role','progressbar');accessible.setAttribute('aria-label','Opening Chat');root.append(accessible);
    }
    const history=source(),loading=history?.state==='loading',failed=history?.state==='failed';
    const popup=document.getElementById('vp3AgentChatPopup');
    const ticking=!disposed && !document.hidden && (loading || (popup && !popup.hidden && popup.querySelector('iframe')));
    if(ticking && !timer)timer=setInterval(paint,500);
    if(!ticking && timer){clearInterval(timer);timer=0;}
    const state=loading?'loading':failed?'failed':'';root.dataset.chatConnection=state;
    meter.hidden=label.hidden=accessible.hidden=!state;if(!state){lastState='';return;}
    const started=Number.isFinite(history.startedAt)?history.startedAt:Date.parse(history.at)-(history.durationMs||0);
    const seconds=Math.floor(Math.max(0,(loading&&Number.isFinite(started)?Date.now()-started:history.durationMs||0))/1000);
    meter.querySelector('[data-chat-load-seconds]').textContent=failed?'!':Math.min(seconds,9999)+'s';
    const rendering=loading&&history.phase==='rendering'&&history.total>0;
    meter.dataset.mode=failed?'failed':rendering?'rendering':'waiting';
    const ring=meter.querySelector('.vp3-chat-progress-ring');
    if(rendering){
      const percent=Math.min(100,Math.max(0,Math.round(100*history.loaded/history.total)));
      accessible.setAttribute('aria-valuemin','0');accessible.setAttribute('aria-valuemax','100');accessible.setAttribute('aria-valuenow',String(percent));
      ring.style.strokeDashoffset=String(195*(1-percent/100));
    }else{accessible.removeAttribute('aria-valuenow');ring.style.removeProperty('stroke-dashoffset');}
    accessible.setAttribute('aria-valuetext',failed?'Chat did not open. Use Retry in Chat.':(rendering?'Showing saved messages':'Waiting for saved messages')+' · '+seconds+' seconds elapsed');
    const text=failed?(history.reason==='timeout'?'Chat timed out · Retry':'Chat unavailable · Retry'):rendering?'Showing messages':'Opening Chat';
    if(text!==lastState){label.textContent=text;lastState=text;}
  }
  document.addEventListener('visibilitychange',paint);
  window.addEventListener('vp3:chat-connection-diagnostics-changed',paint);
  window.addEventListener('vp3:agent-orb-ready',paint);
  for(const event of ['stonefellow:session-expired','stonefellow:logout','pagehide'])window.addEventListener(event,()=>{disposed=true;clearInterval(timer);paint();},{once:true});
  window.VP3ChatLoadingProgressV1=Object.freeze({refresh:paint});paint();
})();
