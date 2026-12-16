(() => {
  'use strict';

  if(window.VP3_CHAT_YOUTUBE_V1)return;
  const videoIdPattern = /^[A-Za-z0-9_-]{11}$/;
  const playlistIdPattern = /^[a-f0-9]{32}$/;
  const brandLogo = new URL('assets/youtube-logo-v1.png', document.currentScript?.src || document.baseURI).href;
  const config = window.VP3_YOUTUBE_PLAYBACK_V1 || {};
  const watchSampleMs = 4000;
  const watchReportSeconds = 12;
  const maxWatchSeconds = 14400;
  const maxPositionMs = 604800000;
  const positions = new Map();
  let captureKey = config.captureKey || '';
  let activePlayer = null;
  let playerApi;
  let pendingRecord = Promise.resolve();
  let lastRecordedPlayback = 0;

  function musicState(active, state) {
    if (typeof active?.onMusicState === 'function') {try{active.onMusicState(state);}catch{}} // An old iframe observer cannot interrupt the owning player.
  }

  async function historyRequest(action, fields = {}, keepalive = false) {
    if (!config.endpoint || !config.csrf) throw new Error('History unavailable');
    const response = await fetch(config.endpoint, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      body: new URLSearchParams({action, csrf_token: config.csrf, ...fields}),
      signal: AbortSignal.timeout(8000), keepalive
    });
    const data = await response.json();
    if (!response.ok || !data.ok) throw Object.assign(new Error('History unavailable'),{status:response.status});
    return data;
  }

  function loadPlayerApi() {
    if (typeof window.YT?.Player === 'function') return Promise.resolve(window.YT);
    if (playerApi) return playerApi;
    playerApi = new Promise((resolve, reject) => {
      const previousReady = window.onYouTubeIframeAPIReady;
      const script = document.createElement('script');
      script.src = 'https://www.youtube.com/iframe_api';
      script.async = true;
      const finish = (error) => {
        clearTimeout(timeout);
        if (window.onYouTubeIframeAPIReady === ready) window.onYouTubeIframeAPIReady = previousReady;
        if (error) { script.remove(); reject(error); }
        else resolve(window.YT);
      };
      const ready = () => {
        try { previousReady?.(); } finally { finish(); }
      };
      const timeout = setTimeout(() => finish(new Error('YouTube controls timed out')), 8000);
      window.onYouTubeIframeAPIReady = ready;
      script.addEventListener('error', () => finish(new Error('YouTube controls unavailable')), {once:true});
      document.head.append(script);
    }).catch(error => { playerApi = null; throw error; });
    return playerApi;
  }

  function newPlay(active) {
    return {
      fields:{...(active.playlistId ? {playlist_id:active.playlistId} : {message_id:active.messageId}), video_id:active.video.video_id,
        play_id:window.crypto?.randomUUID?.(), capture_key:captureKey},
      recorded:false, recording:false, recordAttemptAt:-Infinity, watchedMs:0, sentSeconds:0,
      watchAttemptAt:-Infinity, sending:false, flushPending:false, positionSeq:0, lastPosition:null
    };
  }

  function canCapture(active, play) {
    return active.video.made_for_kids === false && play.fields.capture_key
      && play.fields.capture_key === captureKey && play.fields.play_id && (active.messageId || active.playlistId)
      && !window.VP3ParticipantContinuity?.selectedContext();
  }

  function rememberHistoryWrite(write) {
    pendingRecord = Promise.all([pendingRecord, write]).then(() => undefined);
  }

  function capturePlayback(active) {
    const play = active.play;
    const now = performance.now();
    if (active !== activePlayer || play.recorded || play.recording || !active.panel.isConnected || document.hidden
        || !canCapture(active, play) || now - play.recordAttemptAt < 10000) return;
    play.recording = true;
    play.recordAttemptAt = now;
    play.recordRequest = historyRequest('record', play.fields).then(data => {
      if (data.recorded) {
        play.recorded = true;
        lastRecordedPlayback = Date.now();
        window.dispatchEvent(new Event('vp3:youtube-history-changed'));
      }
    }).catch(() => {}).finally(() => { play.recording = false; });
    rememberHistoryWrite(play.recordRequest);
  }

  function reportWatch(active, play, flush = false) {
    if (!play.recorded || play.watchRejected || !canCapture(active, play)) return;
    const seconds = Math.min(maxWatchSeconds, Math.floor(play.watchedMs / 1000));
    if (seconds <= play.sentSeconds) return;
    if (play.sending) { if (flush) play.flushPending = true; return; }
    const now = performance.now();
    if (!flush && (seconds - play.sentSeconds < watchReportSeconds || now - play.watchAttemptAt < watchReportSeconds * 1000)) return;
    play.watchAttemptAt = now;
    play.sending = true;
    rememberHistoryWrite(historyRequest('watch', {...play.fields, watch_seconds:seconds}, true).then(data => {
      if (data.recorded) play.sentSeconds = seconds;
      else play.watchRejected = true;
    }).catch(() => {}).finally(() => {
      play.sending = false;
      if (play.flushPending) {
        play.flushPending = false;
        reportWatch(active, play, true);
      }
    }));
  }

  function expectedVideo(active) {
    try { return new URL(active.player.getVideoUrl()).searchParams.get('v') === active.video.video_id; }
    catch { return false; }
  }

  const validPosition = value => Number.isSafeInteger(value) && value >= 0 && value <= maxPositionMs;

  function currentPosition(active, ended = false) {
    if (!active.hasPlayed || !expectedVideo(active)) return null;
    if (ended) return 0;
    try {
      const position = Math.round(active.player.getCurrentTime()*1000);
      return validPosition(position) ? position : null;
    } catch { return null; }
  }

  function reportPosition(active, ended = false) {
    const play = active.play;
    if (!config.resumeCapture || play.positionRejected || !canCapture(active,play)) return;
    const position = currentPosition(active,ended);
    if (position === null || play.lastPosition === position) return;
    play.lastPosition = position;
    positions.set(active.video.video_id,position);
    if (positions.size > 120) positions.delete(positions.keys().next().value);
    const sequence = ++play.positionSeq;
    const persist = () => {
      if (!play.recorded || !canCapture(active,play)) return;
      const write = historyRequest('position_save',{...play.fields,position_ms:position,position_seq:sequence},true)
        .then(data => {
          if (!data.recorded) {
            play.positionRejected = true;
            if (positions.get(active.video.video_id) === position) positions.delete(active.video.video_id);
          }
        }).catch(() => { if (play.positionSeq === sequence) play.lastPosition = null; });
      rememberHistoryWrite(write);
    };
    if (play.recorded) persist();
    else if (play.recordRequest) void play.recordRequest.then(persist);
  }

  function sampleWatch(active, final = false) {
    const previous = active.watchSample;
    active.watchSample = null;
    if (document.hidden || !active.panel.isConnected || !canCapture(active, active.play) || !expectedVideo(active)) return;
    try {
      if (!final && active.player.getPlayerState() !== window.YT.PlayerState.PLAYING) return;
      const current = {at:performance.now(), position:active.player.getCurrentTime(), rate:active.player.getPlaybackRate()};
      if (![current.position, current.rate].every(Number.isFinite) || current.position < 0 || current.rate <= 0) return;
      active.watchSample = current;
      if (!previous || !active.play.recorded || previous.rate !== current.rate) return;
      const elapsed = (current.at - previous.at) / 1000;
      const advanced = (current.position - previous.position) / current.rate;
      // Count advancing wall time. Ignore seek jumps, stalled samples and long timer gaps.
      if (elapsed > 0 && elapsed * 1000 <= watchSampleMs * 2 && advanced > 0
          && Math.abs(advanced - elapsed) <= Math.max(0.5, elapsed * 0.15)) {
        active.play.watchedMs += Math.min(advanced, elapsed) * 1000;
      }
    } catch {} // Playback stays available if the iframe cannot expose progress.
  }

  function startWatching(active) {
    active.hasPlayed = true;
    if (document.hidden) return;
    capturePlayback(active);
    if ((!config.watchCapture && !config.resumeCapture) || active.watchTimer || !canCapture(active, active.play)) return;
    if (config.watchCapture) sampleWatch(active);
    active.watchTimer = window.setInterval(() => {
      if (!active.panel.isConnected || !canCapture(active, active.play) || document.hidden) {
        stopWatching(active);
        return;
      }
      capturePlayback(active);
      if (config.watchCapture) {
        sampleWatch(active);
        reportWatch(active, active.play);
      }
      reportPosition(active);
    }, watchSampleMs);
  }

  function stopWatching(active, ended = false) {
    if (config.resumeCapture && (!active.ended || ended)) reportPosition(active,ended);
    if (!active.watchTimer) return;
    window.clearInterval(active.watchTimer);
    active.watchTimer = 0;
    if (config.watchCapture) {
      sampleWatch(active, true);
      active.watchSample = null;
      reportWatch(active, active.play, true);
    }
  }

  function element(tag, className, text) {
    const node = document.createElement(tag);
    node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  function navigationSnapshot(active) {
    if(active!==activePlayer||active.video.made_for_kids!==false||active.ended||!active.dockHandle)return;
    let position=active.navigationPosition||0;try{if(expectedVideo(active)){const n=Math.round(active.player.getCurrentTime()*1000);if(validPosition(n))position=n;}}catch{}
    window.VP3FooterMediaV1?.saveYouTube({message_id:Number(active.messageId),video_id:active.video.video_id,playlist_id:active.playlistId,play_id:active.play.fields.play_id,position_ms:position,paused:active.lastState===2||active.navigationPaused===true});
  }

  function syncDockPlayback(active) {
    if(active!==activePlayer||!active.compactPlayback)return;
    const unavailable=active.interruption==='unavailable';
    let state=active.lastState;try{if(active.ready)state=active.player.getPlayerState();}catch{}
    const playing=[1,3].includes(state);
    active.compactPlayback.textContent=unavailable?'Unavailable':!active.ready?'Loading…':playing?'Pause':'Play';
    active.compactPlayback.setAttribute('aria-label',unavailable?'Video unavailable':!active.ready?'Video loading':playing?'Pause video':'Play video');
    active.compactPlayback.disabled=!active.ready||unavailable;
  }

  function stopPlayer(restoreFocus = false, {preserveNavigation=false,keepLock=false}={}) {
    if (!activePlayer) return;
    if(preserveNavigation)navigationSnapshot(activePlayer);
    stopWatching(activePlayer);
    const active = activePlayer;
    clearInterval(active.navigationTimer);
    if(!preserveNavigation)window.VP3FooterMediaV1?.clearYouTube(!keepLock);
    active.dockHandle?.remove();
    const { panel, button, player } = active;
    activePlayer = null;
    musicState({onMusicState:active.onMusicState}, 'stopped');
    try { player?.destroy(); } catch {}
    panel.remove();
    button.setAttribute('aria-expanded', 'false');
    if (restoreFocus && button.isConnected) button.focus();
  }

  function thumbnailUrl(source, videoId) {
    if (typeof source !== 'string' || source.length > 256) return '';
    try {
      const url = new URL(source);
      if (!['https://i.ytimg.com', 'https://img.youtube.com'].includes(url.origin) ||
          url.username || url.password || url.search || url.hash) return '';
      const parts = url.pathname.split('/');
      return parts.length === 4 && ['vi', 'vi_webp'].includes(parts[1]) && parts[2] === videoId &&
        /^[A-Za-z0-9_]{1,32}\.(?:jpg|webp)$/.test(parts[3]) ? url.href : '';
    } catch {
      return '';
    }
  }

  function openLink(className, label, url) {
    const link = element('a', className, label);
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    return link;
  }

  function setInterruption(active, reason) {
    active.interruption = reason;
    const {status, resume, watch} = active.interruptionControls;
    const position = currentPosition(active) ?? active.leavingPosition ?? active.play.lastPosition ?? active.navigationPosition ?? 0;
    const seconds = Math.floor(position / 1000);
    const labels = {
      away:'Playback paused while you were away.',
      autoplay:'This browser requires a click to start YouTube playback.',
      next:'The next video is ready.',
      unavailable:'YouTube could not play this video in Chat.',
    };
    status.textContent = reason ? labels[reason] : '';
    status.hidden = !reason;
    resume.textContent = reason === 'next' ? 'Play next video'
      : seconds > 0 ? 'Resume at '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0') : 'Resume playback';
    resume.hidden = !reason || reason === 'unavailable';
    const url = new URL('https://www.youtube.com/watch?v=' + active.video.video_id);
    if (seconds > 0) url.searchParams.set('t',String(seconds)+'s');
    watch.href = url.href;
    watch.hidden = !reason || reason === 'next';
    syncDockPlayback(active);
  }

  function playVideo(row, button, video, title, messageId, suggestion, {playlistId='',queue=[],index=-1,musicToken='',onMusicState=null,resumeFromHistory=true,resumeAtMs=null,dockAuthorized=false,navigation=null,continuation=null}={}) {
    const videoId = video.video_id;
    if (document.hidden || window.VP3ParticipantContinuity?.selectedContext() || activePlayer?.button === button) return;
    if(window.VP3FooterMediaV1&&!dockAuthorized){
      const handle=window.VP3FooterMediaV1.playYouTube({message_id:Number(messageId),video_id:videoId,playlist_id:playlistId,position_ms:resumeAtMs||0},{queue,index,musicToken,onMusicState,resumeFromHistory,resumeAtMs});
      return handle?{...handle,isDockProxy:true}:null;
    }
    stopPlayer(false,{keepLock:dockAuthorized});
    const panel = element('div', 'vp3-youtube-player');
    const frame = element('iframe', 'vp3-youtube-frame');
    frame.title = 'YouTube video · ' + title;
    frame.referrerPolicy = 'strict-origin-when-cross-origin';
    frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
    frame.allowFullscreen = true;
    const close = element('button', 'vp3-youtube-close', 'Close player');
    close.type = 'button';
    close.addEventListener('click', () => stopPlayer(true));
    const controls = element('div','vp3-youtube-controls');
    if (queue.length > 1) {
      const previous = element('button','vp3-youtube-close','Previous video');
      previous.type = 'button';
      previous.disabled = index < 1;
      previous.addEventListener('click',() => queue[index-1]?.());
      const next = element('button','vp3-youtube-close','Next video');
      next.type = 'button';
      next.disabled = index >= queue.length-1;
      next.addEventListener('click',() => queue[index+1]?.());
      controls.append(previous,next);
    }
    const status = element('p','vp3-youtube-channel');
    status.setAttribute('role','status');
    status.hidden = true;
    const resumePlayback = element('button','vp3-youtube-close');
    resumePlayback.type = 'button';
    resumePlayback.hidden = true;
    const watch = openLink('vp3-youtube-watch','Open on YouTube','https://www.youtube.com/watch?v=' + videoId);
    watch.hidden = true;
    controls.append(resumePlayback,watch,close);
    panel.append(frame,status,controls);
    const compactPlayback=element('button','vp3-footer-media-playback','Loading…');compactPlayback.type='button';compactPlayback.disabled=true;compactPlayback.setAttribute('aria-label','Video loading');
    const dockHandle=window.VP3FooterMediaV1?.mount('youtube',panel,{title:'YouTube · '+title,compactControl:compactPlayback});
    if(!dockHandle)row.append(panel);
    button.setAttribute('aria-expanded', 'true');
    if (!document.getElementById('chatForm')) window.VP3CompanionRemoteHost?.mount(panel);
    const active = {panel, button, video, messageId, suggestion, playlistId, queue, index, musicToken, onMusicState,dockHandle,compactPlayback,navigationPosition:navigation?.position_ms||0,navigationPaused:navigation?.paused===true,
      interruptionControls:{status,resume:resumePlayback,watch}};
    active.play = newPlay(active);
    if(continuation?.play_id&&/^[a-f0-9-]{36}$/.test(continuation.play_id)){
      active.play.fields.play_id=continuation.play_id;active.play.recorded=continuation.recorded===true;
      active.play.watchedMs=Math.min(maxWatchSeconds,Number(continuation.watch_seconds)||0)*1000;active.play.sentSeconds=active.play.watchedMs/1000;active.play.positionSeq=Number(continuation.position_seq)||0;
    }
    activePlayer = active;
    if(dockHandle)active.navigationTimer=setInterval(()=>navigationSnapshot(active),1000);
    window.VP3_MUSIC_CHAT_V1?.claimSource('youtube',active);
    musicState(active,'starting');
    const resumeActive=() => {
      if (activePlayer !== active || document.hidden || window.VP3ParticipantContinuity?.selectedContext()) return;
      if (active.interruption === 'next') { queue[index+1]?.(); return; }
      active.navigationPaused=false;
      try { active.player.playVideo(); } catch {} // The native Play control is still available.
    };
    resumePlayback.addEventListener('click',resumeActive);
    compactPlayback.addEventListener('click',() => {
      if(activePlayer!==active||!active.ready||document.hidden||window.VP3ParticipantContinuity?.selectedContext())return;
      try{
        if([1,3].includes(active.player.getPlayerState()))pauseForMusic();
        else resumeActive();
      }catch{} // Native state callbacks keep the compact control honest.
    });
    const mount = resume => {
      if (activePlayer !== active || !panel.isConnected) return;
      if (document.hidden) {
        active.pendingMount = () => mount(resume);
        return;
      }
      active.pendingMount = null;
      const params = new URLSearchParams({autoplay:navigation?.paused?'0':'1',playsinline:'1',enablejsapi:'1',origin:location.origin});
      if (validPosition(resume) && resume > 0) params.set('start',String(Math.floor(resume/1000)));
      frame.src = 'https://www.youtube.com/embed/' + videoId + '?' + params;
      loadPlayerApi().then(api => {
        if (activePlayer !== active || !frame.isConnected) return;
        active.player = new api.Player(frame, {events: {
          onReady(event) {
            if (activePlayer !== active) return;
            active.player = event.target;
            active.ready = true;
            try {
              if (validPosition(resume) && (resume % 1000 !== 0||navigation)) event.target.seekTo?.(resume/1000,true);
              active.lastState = event.target.getPlayerState();
              if(navigation?.paused){event.target.pauseVideo();active.lastState=api.PlayerState.PAUSED;setInterruption(active,'away');}
              navigationSnapshot(active);
              if (active.lastState === api.PlayerState.PLAYING) {
                window.VP3_MUSIC_CHAT_V1?.claimSource('youtube',active);
                startWatching(active);
                musicState(active,'playing');
              }
            } catch {} // The iframe has already received the whole-second start.
            syncDockPlayback(active);
          },
          onAutoplayBlocked() {
            if (activePlayer === active) { setInterruption(active,'autoplay'); musicState(active,'blocked'); }
          },
          onError() {
            if (activePlayer === active) { setInterruption(active,'unavailable'); musicState(active,'unavailable'); }
          },
          onStateChange(event) {
            if (activePlayer !== active) return;
            const previous = active.lastState;
            active.lastState = event.data;
            if (event.data === api.PlayerState.PLAYING) {
              window.VP3_MUSIC_CHAT_V1?.claimSource('youtube',active);
              active.navigationPaused=false;
              musicState(active,'playing');
              if (active.interruption) setInterruption(active,null);
              active.offer?.remove();
              if (active.ended) {
                if (!expectedVideo(active)) return;
                active.ended = false;
                active.play = newPlay(active);
              }
              startWatching(active);
            } else {
              const ended = event.data === api.PlayerState.ENDED;
              stopWatching(active,ended);
              if(ended)musicState(active,'ended');
              else if(event.data === api.PlayerState.PAUSED)musicState(active,'paused');
              if (ended) {
                active.ended = true;window.VP3FooterMediaV1?.clearYouTube(false);
                if (queue[index+1]) {
                  if (document.hidden) setInterruption(active,'next');
                  else queue[index+1]();
                } else if(!active.musicToken)void offerMorePicks(active);
              } else if (event.data === api.PlayerState.PAUSED && !active.interruption
                  && (active.wasPlayingWhileLeaving || document.hidden
                    && [api.PlayerState.PLAYING,api.PlayerState.BUFFERING].includes(previous))) {
                setInterruption(active,'away');
              }
            }
            navigationSnapshot(active);
            syncDockPlayback(active);
          }
        }});
      }).catch(() => { if(activePlayer===active)musicState(active,'blocked'); }); // The native iframe controls remain available.
    };
    if(navigation){mount(validPosition(navigation.position_ms)?navigation.position_ms:0);return active;}
    // A selected historical listen supplies its own freshly authorized position.
    // It must never be replaced by the latest cached position for the same video.
    if (resumeAtMs !== null) {
      if (!validPosition(resumeAtMs) || !config.resumeCapture || !canCapture(active, active.play)) {
        stopPlayer(); return null;
      }
      mount(resumeAtMs);
      return active;
    }
    const known = resumeFromHistory ? positions.get(videoId) ?? video.resume_ms : 0;
    if (!config.resumeCapture || !canCapture(active,active.play) || validPosition(known)) {
      mount(config.resumeCapture && canCapture(active,active.play) ? known : 0);
      return active;
    }
    let timer;
    const wait = new Promise(resolve => { timer = setTimeout(() => resolve(0),850); });
    void Promise.race([wait,historyRequest('position',{video_id:videoId,capture_key:captureKey})
      .then(data => data.resume_ms).catch(() => 0)]).then(position => {
        clearTimeout(timer);
        mount(canCapture(active,active.play)?position:0);
      });
    return active;
  }

  async function offerMorePicks(active) {
    const allowed = () => active === activePlayer && active.panel.isConnected && !document.hidden
      && window.VP3_COGNITIVE_PRESENTATION?.allowsMusicOffer?.()
      && !window.STONEFELLOW_CHAT_CONTINUITY?.isBusy?.()
      && !window.VP3ParticipantContinuity?.selectedContext();
    if (!config.proactive || !active.suggestion || active.video.made_for_kids !== false
        || !active.messageId || active.offerRequested || !allowed()) return;
    active.offerRequested = true;
    try {
      const data = await historyRequest('offer', {message_id:active.messageId, video_id:active.video.video_id});
      if (!data.offer || !allowed() || active.player.getPlayerState() !== window.YT.PlayerState.ENDED) return;
      const offer = element('div', 'vp3-youtube-player');
      offer.setAttribute('aria-label', 'Agent music suggestion');
      offer.append(element('p', 'vp3-youtube-channel', 'Want another set of YouTube music picks?'));
      for (const [label, action] of [['Show music picks','picks'],['Snooze for a day','snooze'],['Dismiss','dismiss']]) {
        const button = element('button', 'vp3-youtube-close', label);
        button.type = 'button';
        button.addEventListener('click', async () => {
          if (!allowed()) { offer.remove(); return; }
          if (action === 'picks') {
            const accepted = window.STONEFELLOW_CHAT_CONTINUITY_V87?.requestYoutubePicks?.();
            if (!accepted) return;
          } else if (action === 'snooze') {
            try { await historyRequest('snooze'); }
            catch { button.textContent = 'Retry snooze'; return; }
          }
          offer.remove();
        });
        offer.append(button);
      }
      active.offer = offer;
      active.panel.append(offer);
    } catch {} // An unavailable offer must never interrupt playback.
  }

  function renderSavedPlaylists(target, playlists) {
    if (window.VP3ParticipantContinuity?.selectedContext()) return;
    target.replaceChildren();
    const section = element('section','vp3-youtube-results');
    section.setAttribute('aria-label','Saved YouTube playlists');
    section.dataset.vp3YoutubePrivate = '1';
    section.append(element('strong','vp3-youtube-query','Saved YouTube playlists'));
    const items = Array.isArray(playlists) ? playlists.filter(playlist => playlistIdPattern.test(playlist?.playlist_id)).slice(0,25) : [];
    if (!items.length) section.append(element('p','vp3-youtube-expired','No saved YouTube playlists yet.'));
    const list = element('ul','vp3-youtube-list');
    for (const playlist of items) {
      const row = element('li','vp3-youtube-result');
      const title = typeof playlist.title === 'string' ? playlist.title.slice(0,200) : 'Saved YouTube playlist';
      const open = element('button','vp3-youtube-play',title);
      open.type = 'button';
      open.setAttribute('aria-expanded','false');
      const remove = element('button','vp3-youtube-close','Remove playlist');
      remove.type = 'button';
      const status = element('span','vp3-youtube-channel');
      status.setAttribute('role','status');
      const contents = element('div');
      let generation = 0;
      open.addEventListener('click',async () => {
        const current = ++generation;
        if (open.getAttribute('aria-expanded') === 'true') {
          if (contents.contains(activePlayer?.panel ?? null)) stopPlayer();
          contents.replaceChildren();
          open.setAttribute('aria-expanded','false');
          return;
        }
        open.disabled = true;
        status.textContent = '';
        try {
          const {results} = await historyRequest('playlist_open',{playlist_id:playlist.playlist_id});
          if (!row.isConnected || current !== generation || window.VP3ParticipantContinuity?.selectedContext()) return;
          if (results?.playlist_id !== playlist.playlist_id || !Array.isArray(results.videos) || !results.videos.length) {
            status.textContent = 'These saved videos are unavailable on YouTube.';
            return;
          }
          const anchor = element('div','message-text');
          anchor.hidden = true;
          contents.replaceChildren(anchor);
          open.setAttribute('aria-expanded','true');
          attach(contents,results);
        } catch {
          status.textContent = 'Could not refresh this playlist. Try again.';
        } finally { open.disabled = false; }
      });
      remove.addEventListener('click',async () => {
        remove.disabled = true;
        try {
          await historyRequest('playlist_remove',{playlist_id:playlist.playlist_id});
          ++generation;
          if (activePlayer?.playlistId === playlist.playlist_id) stopPlayer();
          row.remove();
          if (!list.childElementCount) section.append(element('p','vp3-youtube-expired','No saved YouTube playlists yet.'));
          window.dispatchEvent(new Event('vp3:youtube-history-changed'));
        } catch {
          status.textContent = 'Could not remove this playlist.';
          remove.disabled = false;
        }
      });
      if (playlist.available === false) status.textContent = 'The saved video references expired.';
      row.append(open,remove,status,contents);
      list.append(row);
    }
    section.append(list);
    target.append(section);
  }

  function attach(message, result) {
    const messageText = message.querySelector('.message-text');
    if (messageText && result?.saved_playlists === true) {
      const target = element('div');
      message.dataset.vp3YoutubePrivate = '1';
      messageText.after(target);
      renderSavedPlaylists(target,result.playlists);
      return;
    }
    if (!messageText || !Number.isSafeInteger(result?.expires_at) || result.expires_at <= Date.now() / 1000 ||
        !Array.isArray(result.videos)) return;

    const history = result.history === true;
    const savedPlaylist = playlistIdPattern.test(result.playlist_id ?? '') ? result.playlist_id : '';
    const sourceMessageId = Number.isSafeInteger(result.source_message_id) && result.source_message_id > 0
      ? result.source_message_id : null;
    const resultMessageId = () => sourceMessageId ?? message.dataset.chatMessageId;
    if (history) {
      if (window.VP3ParticipantContinuity?.selectedContext()) return;
      message.dataset.vp3YoutubePrivate = '1';
    }
    if (savedPlaylist && window.VP3ParticipantContinuity?.selectedContext()) return;
    const section = element('section', 'vp3-youtube-results');
    const draft = !history && result.suggestion_kind === 'playlist';
    const visibleVideos = result.videos.slice(0, history ? 12 : draft ? 8 : 6);
    const visibleIds = new Set(visibleVideos.filter(video => typeof video?.video_id === 'string').map(video => video.video_id));
    const similarArtists = new Map();
    if (!history && Array.isArray(result.similar_artists)) {
      for (const artist of result.similar_artists.slice(0,3)) {
        if (typeof artist?.artist !== 'string' || typeof artist.video_id !== 'string'
            || !visibleIds.has(artist.video_id) || !videoIdPattern.test(artist.video_id)) continue;
        const name = artist.artist.slice(0,80).trim();
        if (name) similarArtists.set(artist.video_id,name);
      }
    }
    section.setAttribute('aria-label', history ? 'Played in VP3' : (draft ? (savedPlaylist ? 'Saved YouTube playlist' : 'YouTube playlist draft') : 'YouTube search results'));
    const header = element('header', 'vp3-youtube-heading');
    const logo = element('img', 'vp3-youtube-logo');
    logo.src = brandLogo;
    logo.alt = 'YouTube';
    const brand = openLink('vp3-youtube-brand', '', 'https://www.youtube.com/');
    brand.append(logo);
    const query = typeof result.query === 'string' ? result.query.slice(0, 200).trim() : '';
    const title = history ? 'Played in VP3' : (draft && !savedPlaylist ? 'Playlist draft' : (query || 'Video results'));
    header.append(brand, element('strong', 'vp3-youtube-query', title));

    if (!history && !savedPlaylist && config.endpoint) {
      const recent = element('button', 'vp3-youtube-close', 'Recently played');
      recent.type = 'button';
      recent.addEventListener('click', () => window.dispatchEvent(new Event('vp3:youtube-recent')));
      header.append(recent);
    }
    const queue = [];
    let playPlaylist;
    if (draft) {
      const play = element('button','vp3-youtube-close','Play playlist');
      play.type = 'button';
      play.addEventListener('click',() => queue[0]?.());
      header.append(play);
      playPlaylist = play;
      if (config.playlistReady && !savedPlaylist) {
        const savePlaylist = element('button','vp3-youtube-close','Save playlist');
        savePlaylist.type = 'button';
        const status = element('span','vp3-youtube-channel');
        status.setAttribute('role','status');
        savePlaylist.addEventListener('click',async () => {
          if (window.VP3ParticipantContinuity?.selectedContext()) return;
          savePlaylist.disabled = true;
          try {
            await historyRequest('playlist_save',{message_id:resultMessageId() || ''});
            savePlaylist.textContent = 'Playlist saved';
            status.textContent = '';
            window.dispatchEvent(new Event('vp3:youtube-history-changed'));
          } catch {
            status.textContent = 'Could not save this playlist. Try again or remove an older playlist.';
            savePlaylist.disabled = false;
          }
        });
        header.append(savePlaylist,status);
      }
    }
    const savedList = element('div');
    if (config.playlistReady && !savedPlaylist && !history) {
      const saved = element('button','vp3-youtube-close','Saved playlists');
      saved.type = 'button';
      saved.setAttribute('aria-expanded','false');
      saved.addEventListener('click',async () => {
        if (window.VP3ParticipantContinuity?.selectedContext()) return;
        if (saved.getAttribute('aria-expanded') === 'true') {
          if (savedList.contains(activePlayer?.panel ?? null)) stopPlayer();
          savedList.replaceChildren();
          saved.setAttribute('aria-expanded','false');
          return;
        }
        saved.disabled = true;
        try {
          const data = await historyRequest('playlists');
          if (!saved.isConnected) return;
          if (window.VP3ParticipantContinuity?.selectedContext()) return;
          renderSavedPlaylists(savedList,data.playlists);
          saved.setAttribute('aria-expanded','true');
        } catch {
          savedList.replaceChildren(element('p','vp3-youtube-expired','Saved playlists are temporarily unavailable.'));
        } finally { saved.disabled = false; }
      });
      header.append(saved);
    }
    if (!history && result.suggestion_reason) {
      section.append(header, element('p', 'vp3-youtube-channel', String(result.suggestion_reason).slice(0,200)));
      const save = element('button', 'vp3-youtube-close', 'Save this music taste');
      save.type = 'button';
      save.addEventListener('click', async () => {
        if (window.VP3ParticipantContinuity?.selectedContext()) return;
        save.disabled = true;
        try {
          await historyRequest('save_taste', {message_id:resultMessageId() || ''});
          save.textContent = 'Music taste saved';
        } catch {
          save.textContent = 'Retry saving music taste';
          save.disabled = false;
        }
      });
      if (config.endpoint && result.taste_topic && result.taste_topic !== 'music discovery') section.append(save);
    }
    if (similarArtists.size) {
      if (!header.parentNode) section.append(header);
      const suggestions = element('p','vp3-youtube-channel',
        'Similar-artist suggestions: '+[...new Set(similarArtists.values())].join(', ')
        +'. These come from YouTube search results; try the tracks to compare.');
      suggestions.dataset.youtubeSimilarArtists = '1';
      section.append(suggestions);
    }
    const list = element('ul', 'vp3-youtube-list');
    const seen = new Set();
    let playSelected;
    for (const video of visibleVideos) {
      const videoId = video?.video_id;
      if (typeof videoId !== 'string' || !videoIdPattern.test(videoId) || (!history && seen.has(videoId))) continue;
      seen.add(videoId);
      const title = typeof video.title === 'string' ? video.title.slice(0, 200).trim() : '';
      const channel = typeof video.channel_title === 'string' ? video.channel_title.slice(0, 120).trim() : '';
      const row = element('li', 'vp3-youtube-result');
      const expiry = history ? video.expires_at : result.expires_at;
      const canEmbed = typeof video.made_for_kids === 'boolean' && expiry > Date.now() / 1000;
      const button = element(canEmbed ? 'button' : 'div', 'vp3-youtube-play');
      if (canEmbed) {
        button.type = 'button';
        button.setAttribute('aria-label', 'Play in Chat · ' + (title || 'YouTube video'));
        button.setAttribute('aria-expanded', 'false');
        const index = queue.length;
        const start = () => {
          if (expiry <= Date.now() / 1000) {
            if (section.contains(activePlayer?.panel || null)) stopPlayer();
            section.replaceChildren(element('p', 'vp3-youtube-expired', 'These results expired. Search YouTube again.'));
            return;
          }
          const playlist = savedPlaylist || (history && playlistIdPattern.test(video.playlist_id ?? '') ? video.playlist_id : '');
          const musicOffer = !result.initiative_suggestion && (result.music_suggestion === true
            || (result.music_suggestion !== false && Boolean(result.suggestion_reason && result.taste_topic)));
          playVideo(row,button,video,title || 'YouTube video',history ? video.message_id : resultMessageId(),
            musicOffer,{playlistId:playlist,queue,index});
        };
        if (draft) { start.trackTitle=title||'YouTube video';queue.push(start); }
        if (result.selected_video_id === videoId) {
          row.classList.add('vp3-youtube-selected');
          if (result.play_selected === true) playSelected = start;
        }
        button.addEventListener('click',start);
      }
      const thumbnail = thumbnailUrl(video.thumbnail_url, videoId);
      if (thumbnail) {
        const image = element('img', 'vp3-youtube-thumbnail');
        image.src = thumbnail;
        image.alt = '';
        image.loading = 'lazy';
        image.referrerPolicy = 'no-referrer';
        image.addEventListener('error', () => image.remove(), { once: true });
        button.append(image);
      }
      const details = element('span', 'vp3-youtube-details');
      details.append(element('strong', 'vp3-youtube-title', title || 'YouTube video'));
      if (similarArtists.has(videoId)) {
        const credit = element('span','vp3-youtube-channel','Artist suggestion · '+similarArtists.get(videoId));
        credit.dataset.youtubeSimilarArtist = '1';
        details.append(credit);
      }
      if (channel) details.append(element('span', 'vp3-youtube-channel', channel));
      if (history) details.append(element('span', 'vp3-youtube-channel', new Date(video.played_at * 1000).toLocaleString()));
      if (canEmbed) {
        const position = config.resumeCapture ? (positions.get(videoId) ?? video.resume_ms) : null;
        const seconds = validPosition(position) ? Math.floor(position/1000) : 0;
        const resume = seconds >= 1 ? 'Resume at '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0') : 'Play in Chat';
        if (seconds >= 1) button.setAttribute('aria-label',resume+' · '+(title || 'YouTube video'));
        details.append(element('span', 'vp3-youtube-play-label', resume));
      }
      button.append(details);
      const watch = openLink('vp3-youtube-watch', 'Open on YouTube', 'https://www.youtube.com/watch?v=' + videoId);
      row.append(button, watch);
      if (history) {
        const remove = element('button', 'vp3-youtube-close', 'Remove from history');
        remove.type = 'button';
        const status = element('span', 'vp3-youtube-channel');
        status.setAttribute('role', 'status');
        remove.addEventListener('click', async () => {
          remove.disabled = true;
          try {
            const data = await historyRequest('remove', {play_id:video.play_id});
            captureKey = data.capture_key || '';
            positions.clear();
            if (row.contains(activePlayer?.panel || null)) stopPlayer();
            for (const entry of document.querySelectorAll('[data-youtube-play-id]')) {
              if (entry.dataset.youtubePlayId === video.play_id) entry.remove();
            }
            window.dispatchEvent(new Event('vp3:youtube-history-changed'));
          } catch {
            status.textContent = 'Could not remove this entry.';
            remove.disabled = false;
          }
        });
        row.dataset.youtubePlayId = video.play_id;
        row.append(remove, status);
      }
      list.append(row);
    }
    if (!list.childElementCount) return;
    if (playPlaylist) playPlaylist.disabled = queue.length === 0;
    if (!header.parentNode) section.append(header);
    section.append(list);
    if (config.playlistReady && !savedPlaylist && !history) section.append(savedList);
    messageText.after(section);
    if (playSelected) setTimeout(() => { if (section.isConnected) playSelected(); },0);
  }

  window.addEventListener('stonefellow:chat-context-changing', () => {if(!activePlayer?.dockHandle)stopPlayer();});
  window.addEventListener('vp3:participant-selection-changed', () => stopPlayer());
  window.addEventListener('vp3:chat-canvas-view-changed', () => {
    if (!activePlayer?.dockHandle&&document.getElementById('chatThread')?.dataset.view !== 'chat') stopPlayer();
  });
  window.addEventListener('pagehide', () => stopPlayer(false,{preserveNavigation:true}));
  document.addEventListener('visibilitychange', () => {
    const active = activePlayer;
    if (!active) return;
    if (document.hidden) {
      active.wasPlayingWhileLeaving = isPlaying();
      active.leavingPosition = currentPosition(active);
      stopWatching(active);
      return;
    }
    if (active.pendingMount) active.pendingMount();
    if (active.ready) {
      try {
        const state = active.player.getPlayerState();
        active.lastState = state;
        if (state === window.YT.PlayerState.PLAYING) startWatching(active);
        if (state === window.YT.PlayerState.PAUSED && active.wasPlayingWhileLeaving && !active.interruption) {
          setInterruption(active,'away');
        }
        navigationSnapshot(active);
        syncDockPlayback(active);
      } catch {} // Playback stays available without a readable player state.
    }
    active.wasPlayingWhileLeaving = false;
  });

  function isHistoryRequest(text) {
    const phrase = text.trim().toLowerCase().replace(/\s+/g, ' ').replace(/[.!?]+$/, '').replace(/,? please$/, '')
      .replace(/^(?:(?:please|ok(?:ay)?|so|well|hey|tell me|(?:can|could|would) you|let['’]s (?:begin|start)(?: (?:(?:in|with|on) )?(?:the|this) show)?(?: with)?)[\s,.:!?–—-]+)+/, '');
    return /^(?:\/youtube history|played in vp3|(?:(?:show|open|pull up) (?:me )?)?(?:my )?you ?tube (?:(?:playback|listening|watch) )?history)$/.test(phrase)
      || /^what (?:did i (?:play|watch|listen to)|(?:have i|i(?: have|['’]ve)) (?:played|watched|listened to|been (?:playing|watching|listening to)))(?: (?:earlier|recently))? on you ?tube(?: in vp3)?(?: (?:earlier|recently))?$/.test(phrase);
  }

  function command(text) {
    const phrase = text.trim().toLowerCase().replace(/[.!?]+$/, '')
      .replace(/^(?:please |(?:can|could|would) you )+/, '').replace(/,? please$/, '');
    if (/^(?:stop|close)(?: playing)? (?:the )?you ?tube(?: (?:video|player))?$/.test(phrase)) return 'stop';
    if (/^pause(?: playing)? (?:the )?you ?tube(?: (?:video|player))?$/.test(phrase)) return 'pause';
    if ((activePlayer||window.VP3FooterMediaV1?.external()?.isYouTubeOpen?.()) && /^(?:stop|pause)(?: (?:the )?video)?$/.test(phrase)) return phrase.startsWith('stop') ? 'stop' : 'pause';
    if (activePlayer?.queue.length > 1 && /^(?:play )?(?:the )?next(?: you ?tube)?(?: video)?$/.test(phrase)) return 'next';
    if (config.playlistReady && /^(?:\/youtube playlists|(?:(?:show|open|list)(?: me)? )?(?:my )?saved you ?tube playlists)$/.test(phrase)) return 'playlists';
    if (config.endpoint) {
      if (isHistoryRequest(text)) return 'recent';
      if (Date.now() - lastRecordedPlayback < 30 * 60 * 1000
          && /^what was (?:that|the) (?:song|video) i (?:played|watched|listened to)(?: earlier)?$/.test(phrase)) return 'recent';
    }
    return null;
  }

  async function runCommand(action) {
    const parent=window.VP3FooterMediaV1?.external();if(parent&&['stop','pause','next'].includes(action))return parent.youtubeCommand(action);
    if (action === 'playlists') {
      try {
        const data = await historyRequest('playlists');
        return {answer:'Here are your saved YouTube playlists.',results:{saved_playlists:true,playlists:data.playlists}};
      } catch { return {answer:'Saved YouTube playlists are temporarily unavailable.'}; }
    }
    if (action === 'recent') {
      try {
        await pendingRecord;
        const data = await historyRequest('recent');
        if (data.history.length) return {answer:'Here’s what you recently played on YouTube in VP3.', results:{
          history:true, expires_at:Math.max(...data.history.map(video => video.expires_at)), videos:data.history
        }};
        return {answer:data.enabled ? 'Your Played in VP3 history is empty.' : 'You can enable Played in VP3 history in Connections.',
          settings:!data.enabled};
      } catch {
        return {answer:'Played in VP3 history is unavailable. Check your YouTube skill in Connections.', settings:true};
      }
    }
    const active = activePlayer;
    if (!active) return {answer:'There’s no YouTube player open in this Chat.'};
    if (action === 'stop') {
      stopPlayer();
      return {answer:'I closed the YouTube player.'};
    }
    if (action === 'next') {
      const next = active.queue[active.index+1];
      if (!next) return {answer:'You’re at the last video in this playlist.'};
      next();
      return {answer:'Playing the next video in this playlist.'};
    }
    if (!active.ready) return {answer:'YouTube pause is unavailable right now. Use the player’s Pause button or say “Stop YouTube” to close it.'};
    try {
      active.wasPlayingWhileLeaving = false;
      if (['away','autoplay'].includes(active.interruption)) setInterruption(active,null);
      active.player.pauseVideo();
      return {answer:'I asked the YouTube player to pause.'};
    } catch {
      return {answer:'I couldn’t pause YouTube. Try the player’s Pause button.'};
    }
  }

  function isPlaying() {
    const parent=window.VP3FooterMediaV1?.external();if(parent)return parent.isYouTubePlaying();
    if (!activePlayer?.panel.isConnected) return false;
    try {
      const state = activePlayer.player?.getPlayerState();
      return state === 1 || state === 3;
    } catch { return false; }
  }

  function pauseForMusic() {
    const parent=window.VP3FooterMediaV1?.external();if(parent){parent.youtubePause();return;}
    const active = activePlayer;
    if (!active) return;
    if (!active.ready || !active.player?.pauseVideo) { stopPlayer(); return; }
    active.wasPlayingWhileLeaving = false;
    try { active.player.pauseVideo(); stopWatching(active); musicState(active,'paused'); }
    catch { stopPlayer(); }
  }

  // Music Chat supplies a freshly resolved source result. The existing iframe,
  // observation and receipt path continue to own YouTube playback/history.
  function playMusic(host, button, resolved, observer = {}) {
    const result = resolved?.youtube_results;
    const videos = result?.videos;
    const video = Array.isArray(videos) && videos.length === 1 ? videos[0] : null;
    const messageId = Number(resolved?.source_message_id || result?.source_message_id || 0);
    const playlistId = resolved?.youtube_playlist_id || result?.playlist_id || '';
    const resumeAtMs = resolved?.resume_ms === undefined ? null : resolved.resume_ms;
    if (!host?.isConnected || !button?.isConnected || !video || !videoIdPattern.test(video.video_id || '')
        || typeof video.made_for_kids !== 'boolean' || !Number.isSafeInteger(result.expires_at)
        || result.expires_at * 1000 <= Date.now() || !Number.isSafeInteger(messageId) || messageId < 1
        || playlistId && !playlistIdPattern.test(playlistId) || resumeAtMs !== null && !validPosition(resumeAtMs) || document.hidden
        || window.VP3ParticipantContinuity?.selectedContext?.()) return null;
    const active = playVideo(host, button, video, typeof video.title === 'string' ? video.title : 'YouTube selection',
      messageId, false, {playlistId, musicToken:String(observer.token || ''),
        onMusicState:observer.onState, resumeFromHistory:false, resumeAtMs});
    if (!active) return null;
    if(active.isDockProxy)return active;
    return {
      receipt() {
        const play = active.play;
        return activePlayer === active && play.recorded && canCapture(active, play)
          ? {kind:active.playlistId ? 'p' : 'y', id:play.fields.play_id} : null;
      },
      pause() { if(activePlayer===active)pauseForMusic(); },
      resume() {
        if(activePlayer!==active||!active.ready||document.hidden)throw new Error('Use Play to reopen this YouTube selection.');
        window.VP3_MUSIC_CHAT_V1?.claimSource('youtube',active);
        active.player.playVideo();
      },
      stop() { if(activePlayer===active)stopPlayer(); }
    };
  }

  function playDockSource(source,options={}) {
    if(source?.owner_user_id!==Number(config.ownerId)||!videoIdPattern.test(source.video?.video_id||'')||source.expires_at*1000<=Date.now())return null;
    const fresh=source.playback||{};captureKey=typeof fresh.captureKey==='string'?fresh.captureKey:'';config.captureKey=captureKey;config.watchCapture=fresh.watchCapture===true;config.resumeCapture=fresh.resumeCapture===true;config.playlistReady=fresh.playlistReady===true;
    const host=document.createElement('div'),button=document.createElement('button');
    const active=playVideo(host,button,source.video,source.video.title||'YouTube video',source.source_message_id,false,{...options,playlistId:source.playlist_id,dockAuthorized:true,navigation:options.restore?{position_ms:options.position_ms,paused:options.paused}:null,continuation:source.continuation});
    if(!active)return null;return {receipt:()=>activePlayer===active&&active.play.recorded&&canCapture(active,active.play)?{kind:active.playlistId?'p':'y',id:active.play.fields.play_id}:null,pause:()=>{if(activePlayer===active)pauseForMusic();},resume:()=>{if(activePlayer===active)active.player?.playVideo();},stop:()=>{if(activePlayer===active)stopPlayer();}};
  }

  function remotePlayer() {
    const a = activePlayer;
    if (!a?.ready || !a.panel.isConnected || !expectedVideo(a)) return null;
    const player = a.player, next = a.queue[a.index+1];
    const music=a.musicToken && window.VP3_MUSIC_CHAT_V1;
    const upcoming=music?music.remoteTitles():a.queue.slice(a.index+1).map(start=>start.trackTitle||'YouTube video');
    return {upcoming,editable:!!music,track:a.video.video_id,key:a,title:a.video.title || 'YouTube video',cover:'https://i.ytimg.com/vi/'+a.video.video_id+'/hqdefault.jpg',
      position:player.getCurrentTime(),duration:player.getDuration(),paused:player.getPlayerState()!==1,next:upcoming.length>0,
      apply({command,position,track_id}) {
        if(command==='queue_next'||command==='queue_end')return music?.remoteEnqueue(track_id,command);
        if (command==='play') player.playVideo();
        if (command==='pause') pauseForMusic();
        if (command==='seek') player.seekTo(position,true);
        if (command==='next') return music?music.runCommand('next'):next?.();
      }
    };
  }
  function mountCheckIn(post,current,stageSearch) {
    const {owner_user_id:owner,agent_id:agent,conversation_id:chat,message_id:message}=post;
    if(!config.ownerId||Number(config.ownerId)!==owner||!current())return;
    const fields={owner_id:owner,agent_id:agent,conversation_id:chat,message_id:message};
    const intro=post.element.querySelector('.message-text');
    const original=intro?.textContent?.trim();
    const generic=['Want to watch something on YouTube?','What do you like to watch or listen to on YouTube?',
      'What would you like to revisit on YouTube?'].includes(original);
    const shelf=element('section','vp3-youtube-results vp3-youtube-checkin');
    shelf.setAttribute('aria-label','YouTube for you');
    const live=()=>current()&&!window.VP3ParticipantContinuity?.selectedContext?.();
    let disposed=false,busy=false;
    function dispose(){
      disposed=true;
      if(generic&&shelf.isConnected)intro.hidden=false;
      shelf.remove();
      window.removeEventListener('vp3:youtube-history-changed',refresh);
    }
    function button(label,handler) {
      const b=element('button','vp3-youtube-choice',label);
      b.type='button';
      b.addEventListener('click',event=>{
        if(event.isTrusted&&!busy&&!disposed&&live())handler(b);
      });
      return b;
    }
    const notice=element('span','vp3-youtube-note');
    notice.setAttribute('role','status');
    function search(query){
      notice.textContent=stageSearch(query)?'Review the search in Chat and send it when ready.':'Finish your current draft before starting a search.';
    }
    function time(ms) {
      const seconds=Math.floor(ms/1000);
      return Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
    }
    function render(card){
      const history=card.resume.length+card.recent.length>0;
      const title=history?'Your YouTube picks':card.interest?'Explore YouTube':'What do you like to watch or listen to on YouTube?';
      const head=element('strong','',title);
      shelf.replaceChildren(head);
      const groups=[['resume','Continue watching'],['recent','Recently watched'],['suggestions','Suggested for you']];
      for(const [key,label] of groups){
        if(!card[key].length)continue;
        const section=element('div','vp3-youtube-shelf');
        section.append(element('strong','',label));
        for(const video of card[key]){
          const row=element('div','vp3-youtube-pick');
          const pos=key==='resume'?video.resume_ms:0;
          const info=element('div','');
          info.append(element('b','',video.title),element('small','',video.channel_title));
          if(video.reason)info.append(element('small','',video.reason));
          const play=button(pos?'Resume '+time(pos):'Play',b=>request({},fresh=>{
            const match=fresh[key].find(v=>v.video_id===video.video_id&&v.message_id===video.message_id&&v.playlist_id===video.playlist_id);
            if(!match||match.expires_at*1000<=Date.now()){
              render(fresh);notice.textContent='Your picks changed. Choose again.';return;
            }
            playVideo(row,b,match,match.title,match.message_id,false,{playlistId:match.playlist_id||'',
              resumeFromHistory:false,resumeAtMs:match.resume_ms||null});
          }));
          play.setAttribute('aria-label',play.textContent+' · '+video.title);
          row.append(info,play);
          section.append(row);
        }
        shelf.append(section);
      }
      if(history&&!card.suggestions.length&&card.searches.length){
        shelf.append(element('strong','','Explore more like your recent plays'));
        for(const query of card.searches)shelf.append(button('Search YouTube for '+query,()=>search(query)));
      }
      const editor=element('div','vp3-youtube-topic');
      const topic=element('input','');
      topic.type='text';topic.maxLength=120;topic.value=card.interest;
      topic.placeholder='An artist, channel or topic';
      topic.setAttribute('aria-label','YouTube interest');
      const save=value=>request({topic:value,revision:card.revision},fresh=>{
        render(fresh);
        notice.textContent=value?'Your Media specialist will use this for YouTube picks.':'YouTube interest forgotten.';
      });
      function useTopic(action){
        const value=topic.value.trim();
        if(!value||/[<>\p{C}]/u.test(value)){topic.focus();notice.textContent='Enter an artist, channel or topic.';return;}
        action(value);
      }
      editor.append(topic,button('Remember',()=>useTopic(save)),button('Search YouTube',()=>useTopic(search)));
      if(card.interest){
        const saved=element('div','vp3-youtube-topic');
        saved.append(button('Search YouTube for '+card.interest,()=>search(card.interest)),
          button('Change',()=>{editor.hidden=false;topic.focus();}),button('Forget',()=>save('')));
        shelf.append(saved);
        editor.hidden=true;
      }else if(!history){
        shelf.append(element('span','vp3-youtube-note','Choose a starting point or add your own. Remember saves it for your Media specialist.'));
        for(const example of ['Live music','Cooking','Documentaries'])editor.append(button(example,()=>{topic.value=example;topic.focus();}));
      }
      if(history&&!card.interest){
        editor.hidden=true;
        shelf.append(button('Teach me what you like',b=>{b.hidden=true;editor.hidden=false;topic.focus();}));
      }
      shelf.append(editor);
      if(!card.recording){
        const note=element('span','vp3-youtube-note','VP3 playback history is off. ');
        if(config.connections){const link=element('a','','History settings');link.href=config.connections;note.append(link);}
        shelf.append(note);
      }
      shelf.append(notice);
      if(!shelf.isConnected){
        if(generic)intro.hidden=true;
        post.actions.before(shelf);
        window.addEventListener('vp3:youtube-history-changed',refresh);
      }
    }
    async function request(extra={},show=render){
      if(disposed||busy||!live())return;
      busy=true;
      shelf.setAttribute('aria-busy','true');
      notice.textContent='';
      try{
        const {card}=await historyRequest('topic' in extra?'checkin_interest':'checkin',{...fields,...extra});
        if(disposed||!live()||card?.owner!==owner||card.agent!==agent||card.chat!==chat||card.message!==message)return dispose();
        show(card);
      }catch(error){
        if(!live()||error.status===403||error.status===409||error.status===404)return dispose();
        notice.textContent='Could not update your YouTube picks. Try again.';
      }finally{busy=false;shelf.removeAttribute('aria-busy');}
    }
    function refresh(){
      if(!live())return dispose();
      if(!shelf.contains(document.activeElement)&&!shelf.contains(activePlayer?.panel||null))void request();
    }
    void request();
    return dispose;
  }

  window.VP3_CHAT_YOUTUBE_V1 = Object.freeze({mountCheckIn,remotePlayer,playDockSource,stopDock:()=>stopPlayer(),isOpen:()=>!!activePlayer,attach, command, runCommand, isPlaying, playMusic, pauseForMusic, settingsUrl:config.connections});
})();
