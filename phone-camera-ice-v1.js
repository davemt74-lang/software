(() => {
  'use strict';

  // A single video description is posted to each private viewer. Some browsers
  // deliver candidates before they appear in localDescription, or a task later
  // than the "complete" event. Subscribe before applying the local description.
  function gather(peer, signal, description) {
    return new Promise((resolve, reject) => {
      const candidates = new Set();
      let settled = false, grace;
      const timeout = setTimeout(finish, 9000);
      function clean() {
        settled = true;
        clearTimeout(timeout);
        clearTimeout(grace);
        peer.removeEventListener('icegatheringstatechange', changed);
        peer.removeEventListener('icecandidate', collect);
        signal?.removeEventListener('abort', abort);
      }
      function abort() {
        clean();
        reject(new DOMException('Camera session closed', 'AbortError'));
      }
      function finish() {
        if (settled) return;
        let sdp = peer.localDescription?.sdp || '';
        clean();
        if (!/^a=candidate:/m.test(sdp) && candidates.size && (sdp.match(/^m=/gm)||[]).length===1 && /^m=video /m.test(sdp)) {
          const lines = [...candidates].map(value=>'a='+value+'\r\n').join('');
          const end = sdp.search(/^a=end-of-candidates/m);
          sdp = end<0 ? sdp.trimEnd()+'\r\n'+lines : sdp.slice(0,end)+lines+sdp.slice(end);
        }
        if (/^a=candidate:/m.test(sdp)) resolve(sdp);
        else reject(Object.assign(new Error('The camera connection could not find a network route.'),{code:'camera_route_unavailable'}));
      }
      function collect({candidate}) {
        if (!candidate) { changed();return; }
        if (candidate.sdpMLineIndex===0 && /^candidate:[\x20-\x7e]{1,1024}$/.test(candidate.candidate) && candidates.size<32) {
          candidates.add(candidate.candidate);
        }
      }
      function changed() {
        if (!settled && peer.iceGatheringState==='complete' && !grace) {
          grace=setTimeout(finish,/^a=candidate:/m.test(peer.localDescription?.sdp||'') ? 0 : 250);
        }
      }
      if (signal?.aborted) return abort();
      signal?.addEventListener('abort', abort, {once:true});
      peer.addEventListener('icecandidate', collect);
      peer.addEventListener('icegatheringstatechange', changed);
      if (description) {
        peer.setLocalDescription(description).then(changed,error=>{if(!settled){clean();reject(error);}});
      } else changed();
    });
  }

  window.VP3PhoneCameraICE = {gather,describe:gather};
})();
