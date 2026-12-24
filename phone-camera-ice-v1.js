(() => {
  'use strict';

  // One bundled camera description is posted to each private viewer. Some browsers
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
        // Candidate events below belong to the video section (index 0).
        // Insert before the next m-line, never at the end of the audio section.
        const sections=sdp.split(/(?=^m=)/m);
        if (candidates.size && /^m=video /.test(sections[1]||'') && !/^a=candidate:/m.test(sections[1])) {
          const lines=[...candidates].map(value=>'a='+value+'\r\n').join('');
          const end=sections[1].search(/^a=end-of-candidates/m);
          sections[1]=end<0 ? sections[1].trimEnd()+'\r\n'+lines : sections[1].slice(0,end)+lines+sections[1].slice(end);
          sdp=sections.join('');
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

  // Limit only the affected outgoing peer. Leave the camera and recording track alone.
  const limits = [null,
    {maxBitrate:850000, maxFramerate:22, scaleResolutionDownBy:1.5},
    {maxBitrate:360000, maxFramerate:15, scaleResolutionDownBy:2}];

  function monitor(peer, sender) {
    let previous, original, busy=false, sampledAt=0, healthy=0, level=0, limited=false;
    const result={label:'', weak:false, adjusting:false, fps:null};
    async function adapt(next) {
      if (level===next || !sender?.getParameters || !sender.setParameters || limited) return;
      try {
        const params=sender.getParameters();
        if (params.encodings?.length!==1) return;
        const encoding=params.encodings[0];
        original ??= {...encoding};
        for (const key of Object.keys(limits[1])) {
          if (!next) {
            if (original[key]===undefined) delete encoding[key];
            else encoding[key]=original[key];
          } else {
            const value=limits[next][key];
            encoding[key]=key==='scaleResolutionDownBy' ? Math.max(value,original[key]||1)
              : Math.min(value,original[key]??Infinity);
          }
        }
        await sender.setParameters(params);
        level=next;
      } catch (error) {
        // Older WebKit engines manage video rates themselves.
        limited=['NotSupportedError','InvalidModificationError','TypeError'].includes(error.name);
      }
    }
    async function sample() {
      const now=Date.now();
      if (busy || now-sampledAt<1800 || !peer.getStats || peer.connectionState==='closed') return;
      busy=true;
      sampledAt=now;
      try {
        const report=await peer.getStats();
        if (peer.connectionState==='closed') return;
        let media, remote, pair, transport;
        report.forEach(row=>{
          if (row.type==='transport') transport=row;
          if (row.type==='candidate-pair' && row.nominated && row.state==='succeeded') pair=row;
          if ((row.kind||row.mediaType)!=='video') return;
          if (row.type===(sender?'outbound-rtp':'inbound-rtp')) media=row;
          if (row.type==='remote-inbound-rtp') remote=row;
        });
        if (!media) return;
        pair=report.get(transport?.selectedCandidatePairId)||pair;
        remote=report.get(media.remoteId)||remote;
        const old=previous?.id===media.id ? previous : null;
        const packets=sender ? media.packetsSent : media.packetsReceived;
        const lost=sender ? remote?.packetsLost : media.packetsLost;
        const frames=sender ? media.framesEncoded : media.framesDecoded;
        const time=media.timestamp||now;
        previous={id:media.id,packets,lost,frames,time};
        const elapsed=time-(old?.time??time);
        const fps=media.framesPerSecond??(elapsed>0 ? (frames-old.frames)*1000/elapsed : NaN);
        const missed=Math.max(0,lost-old?.lost);
        const sent=packets-old?.packets;
        const loss=sender && Number.isFinite(remote?.fractionLost) ? remote.fractionLost :
          sent>0 && Number.isFinite(missed) ? missed/(sender?sent:sent+missed) : null;
        const rtt=remote?.roundTripTime??pair?.currentRoundTripTime;
        const capacity=sender ? pair?.availableOutgoingBitrate : undefined;
        const severe=loss>=0.08 || rtt>0.65 || (capacity>0 && capacity<450000) || media.jitter>0.15;
        const weak=severe || loss>=0.03 || rtt>0.35 || (capacity>0 && capacity<1000000)
          || media.jitter>0.07 || media.qualityLimitationReason==='bandwidth';
        const flowing=Number.isFinite(fps)?fps>0:sent>0;
        const advancing=flowing && (Number.isFinite(loss)||Number.isFinite(rtt)||capacity>0);
        if (weak) {
          healthy=0;
          await adapt(Math.max(level,severe?2:1));
        } else if (level && advancing && ++healthy>=3) {
          healthy=0;
          await adapt(level-1);
        } else if (!advancing) healthy=0;
        result.weak=weak;
        result.adjusting=level>0;
        result.fps=Number.isFinite(fps)?Math.max(0,Math.round(fps)):null;
        const quality=level?'Quality reduced':weak?'Weak connection':
          flowing && fps<10?'Low frame rate':flowing?'Video flowing':'';
        result.label=[quality,media.frameHeight>0?media.frameHeight+'p':'',
          result.fps>0?result.fps+' fps':''].filter(Boolean).join(' · ');
      } catch { /* Independent frame checks remain active without statistics. */ }
      finally { busy=false; }
    }
    return {sample,result};
  }

  function pageKey() {
    if (!window.crypto?.getRandomValues) return null;
    return Array.from(window.crypto.getRandomValues(new Uint8Array(16)),byte=>byte.toString(16).padStart(2,'0')).join('');
  }

  window.VP3PhoneCameraICE = {gather,describe:gather,monitor,pageKey};
})();
