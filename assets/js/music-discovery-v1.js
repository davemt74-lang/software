(() => {
  'use strict';
  if (window.VP3_MUSIC_DISCOVERY_V1) return;
  const config = window.VP3_MUSIC_DISCOVERY_V1_CONFIG || {};
  const protocol = 'vp3_music_discovery_v1';
  const attached = new WeakMap();
  const records = new Set();
  let active = null, serial = 0, interaction = 0;
  const copy = value => JSON.parse(JSON.stringify(value));
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const nonnegative = value => Number.isSafeInteger(value) && value >= 0;
  const hex = (value, length) => typeof value === 'string' && new RegExp('^[a-f0-9]{' + length + '}$').test(value);
  const text = (value, limit = 300) => typeof value === 'string' ? value.slice(0, limit) : '';
  const string = (value, limit = 300) => typeof value === 'string' && value.length <= limit;
  const nullableText = (value, limit = 600) => value === null || string(value, limit);
  const node = (tag, className = '', content = '') => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (content) element.textContent = content;
    return element;
  };
  const button = (label, handler, data = '') => {
    const element = node('button', '', label);
    element.type = 'button';
    if (data) element.dataset[data] = '';
    element.addEventListener('click', handler);
    return element;
  };
  function selection(value) {
    if (!value || !nonnegative(value.index)) return null;
    if (value.kind === 'result' && value.index < 25 && hex(value.result_id, 32) && hex(value.revision, 64)) {
      return {kind:'result', result_id:value.result_id, revision:value.revision, index:value.index};
    }
    for (const kind of ['playlist', 'session']) if (value.kind === kind && value.index < 100
        && hex(value[kind + '_id'], 32) && positive(value.revision)) {
      return {kind, [kind + '_id']:value[kind + '_id'], revision:value.revision, index:value.index};
    }
    return null;
  }
  const selectionKey = value => JSON.stringify(selection(value));
  function scopeCurrent(scope) {
    const live = window.STONEFELLOW_CHAT || {};
    const cid = Number(window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.() ?? live.initialConversationId ?? 0);
    return positive(scope?.owner_user_id) && scope.owner_user_id === Number(config.userId)
      && scope.owner_user_id === Number(live.userId) && nonnegative(scope.agent_id)
      && scope.agent_id === Number(config.agentId || 0) && scope.agent_id === Number(live.agentId || 0)
      && positive(scope.conversation_id) && scope.conversation_id === cid
      && String(live.csrf || '') === String(config.csrf || '') && Boolean(config.csrf)
      && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function current(record) {
    return records.has(record) && record.host.isConnected && record.controls.isConnected
      && scopeCurrent(record.payload) && record.isCurrent?.() !== false
      && ['owner_user_id', 'agent_id', 'conversation_id'].every(key => record.payload[key] === record.scope[key])
      && (!record.getSelection || selectionKey(record.getSelection()) === selectionKey(record.selection));
  }
  function panelCurrent(panel) {
    return active === panel && panel.root.isConnected && current(panel.record)
      && selectionKey(panel.selection) === selectionKey(panel.record.selection);
  }
  function reveal(panel, observedInteraction) {
    if (!panelCurrent(panel) || observedInteraction !== interaction) return;
    const focus = document.activeElement;
    if (focus && focus !== document.body && !panel.root.contains(focus) && !panel.record.controls.contains(focus)) return;
    panel.title.focus({preventScroll:true}); panel.root.scrollIntoView?.({block:'start', behavior:'auto'});
  }
  function safeUrl(value, external = false) {
    if (!string(value, 2048) || !value) return '';
    try {
      const url = new URL(value, location.href);
      if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password) return '';
      if (external) return url.protocol === 'https:' && ['www.youtube.com', 'youtube.com'].includes(url.hostname) ? url.href : '';
      return url.origin === location.origin ? url.href : '';
    } catch (_) { return ''; }
  }
  function link(label, value, external = false) {
    const href = safeUrl(value, external);
    if (!href) return null;
    const anchor = node('a', 'vp3-discovery-link', label); anchor.href = href;
    // Profiles are an explicit destination; leave the source Chat and its draft open.
    anchor.target = '_blank'; anchor.rel = 'noopener noreferrer';
    return anchor;
  }
  function appendLink(host, label, value, external = false) {
    const anchor = link(label, value, external); if (anchor) host.append(anchor);
  }
  function validAlbum(value) {
    return value && positive(value.id) && string(value.title) && nullableText(value.release_date, 10)
      && (value.release_date === null || /^\d{4}-\d{2}-\d{2}$/.test(value.release_date))
      && (value.cover_url === null || Boolean(safeUrl(value.cover_url))) && Boolean(safeUrl(value.profile_url));
  }
  function validRecording(value) {
    return value && positive(value.catalog_track_id) && string(value.recording_id, 64)
      && typeof value.source_id === 'string' && /^[1-9][0-9]{0,15}$/.test(value.source_id)
      && string(value.title) && (value.album === null || validAlbum(value.album))
      && (value.duration_seconds === null || nonnegative(value.duration_seconds))
      && (value.track_number === undefined || nonnegative(value.track_number))
      && (value.genre === undefined || string(value.genre))
      && (value.cover_url === null || Boolean(safeUrl(value.cover_url)))
      && (value.native_revision === null || hex(value.native_revision, 64))
      && typeof value.available === 'boolean' && nullableText(value.reason)
      && Boolean(safeUrl(value.profile_url)) && Boolean(safeUrl(value.track_url))
      && (value.audio_url === null || Boolean(safeUrl(value.audio_url)));
  }
  function validArtist(value, origin) {
    if (value === null) return true;
    if (!value || !string(value.name)) return false;
    if (value.kind === 'vp3_artist') return origin.source === 'vp3' && positive(value.workspace_id)
      && positive(value.artist_user_id) && Boolean(safeUrl(value.profile_url));
    if (value.kind !== 'youtube_channel' || origin.source !== 'youtube' || !nullableText(value.reason)) return false;
    const video = safeUrl(value.video_url, true);
    if (!video || value.video_url !== 'https://www.youtube.com/watch?v=' + origin.source_id) return false;
    if (value.channel_id === null) return value.channel_url === null;
    const channel = safeUrl(value.channel_url, true);
    return typeof value.channel_id === 'string' && /^UC[A-Za-z0-9_-]{22}$/.test(value.channel_id)
      && Boolean(channel) && new URL(channel).pathname === '/channel/' + value.channel_id;
  }
  function validEnvelope(value, panel) {
    const scope = panel.record.payload;
    const origin = value?.origin;
    const originTrack = origin?.track_url;
    let validOriginTrack = originTrack === null;
    if (origin?.source === 'youtube') {
      validOriginTrack = /^[A-Za-z0-9_-]{11}$/.test(origin.source_id)
        && originTrack === 'https://www.youtube.com/watch?v=' + origin.source_id
        && value.artist?.kind === 'youtube_channel' && originTrack === value.artist.video_url;
    } else if (origin?.source === 'vp3') validOriginTrack ||= Boolean(safeUrl(originTrack));
    return value?.ok === true && value.protocol === protocol && scopeCurrent(value)
      && ['owner_user_id', 'agent_id', 'conversation_id'].every(key => value[key] === scope[key])
      && string(value.checked_at, 40) && Number.isFinite(Date.parse(value.checked_at))
      && origin && selectionKey(origin.selection) === selectionKey(panel.selection)
      && origin.source === panel.record.item.source && origin.source_id === panel.record.item.source_id
      && string(origin.title) && (origin.catalog_track_id === null || positive(origin.catalog_track_id))
      && (origin.source !== 'youtube' || origin.catalog_track_id === null)
      && validOriginTrack && validArtist(value.artist, origin);
  }
  function validPage(value, kind) {
    const max = kind === 'albums' ? 20 : 25, validate = kind === 'albums' ? validAlbum : validRecording;
    return value && Array.isArray(value.items) && value.items.length <= max && value.items.every(validate)
      && typeof value.has_more === 'boolean' && nonnegative(value.scanned) && value.scanned <= 200
      && (value.has_more ? nonnegative(value.next_after) : value.next_after === null || nonnegative(value.next_after));
  }
  function validRead(value) {
    return ['artist', 'album'].includes(value.view) && ['available', 'unavailable'].includes(value.status)
      && nullableText(value.reason) && (value.album === null || validAlbum(value.album))
      && validPage(value.albums, 'albums') && validPage(value.recordings, 'recordings')
      && ['play', 'ask', 'research'].every(key => typeof value.capabilities?.[key] === 'boolean');
  }
  function display(panel, message, error = false) {
    if (!panelCurrent(panel)) return;
    panel.status.textContent = message; panel.status.hidden = !message;
    panel.status.className = 'vp3-discovery-status' + (error ? ' is-error' : '');
  }
  function setBusy(panel, busy, expected = null) {
    if (!panelCurrent(panel)) return;
    if (expected !== null && expected !== panel.busyGeneration) return;
    if (busy || expected === null) panel.busyGeneration += 1;
    panel.busy = busy; panel.root.setAttribute('aria-busy', String(busy));
    for (const control of panel.root.querySelectorAll('button')) {
      if (control.dataset.discoveryClose !== undefined) continue;
      control.disabled = busy || control.dataset.discoveryDisabled === 'true';
    }
    return panel.busyGeneration;
  }
  function close(restoreFocus = true) {
    const previous = active; active = null; serial += 1;
    if (!previous) return;
    previous.controller?.abort(); previous.root.remove();
    for (const control of previous.record.controls.querySelectorAll('button')) control.setAttribute('aria-expanded', 'false');
    if (restoreFocus && previous.opener?.isConnected && current(previous.record)) previous.opener.focus();
  }
  function unavailable(panel, message, refresh = false) {
    if (!panelCurrent(panel)) { if (active === panel) close(false); return; }
    panel.data = null; panel.body.replaceChildren(); panel.title.textContent = 'Discovery unavailable';
    panel.checked.textContent = ''; display(panel, message, true);
    if (refresh) panel.body.append(button('Refresh original song selection', () => {
      if (!panelCurrent(panel)) return;
      const refreshSource = panel.record.onUnavailable; close(false); refreshSource?.();
    }, 'discoveryRefreshSource'));
  }
  async function request(panel, action, fields = {}) {
    if (!panelCurrent(panel) || document.hidden) throw new Error('Return to this Chat before continuing.');
    const endpoint = safeUrl(config.endpoint);
    if (!endpoint || !new URL(endpoint).pathname.endsWith('/api/music-discovery-v1.php')) throw new Error('Music discovery is unavailable.');
    const controller = new AbortController(); panel.controller?.abort(); panel.controller = controller;
    const requestSerial = ++serial; panel.requestSerial = requestSerial;
    const timer = setTimeout(() => controller.abort(), 15000);
    try {
      const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error',
        headers:{'Content-Type':'application/json', 'Accept':'application/json'}, signal:controller.signal,
        body:JSON.stringify({protocol, csrf_token:config.csrf, action,
          agent_id:panel.record.payload.agent_id, conversation_id:panel.record.payload.conversation_id,
          selection:panel.selection, ...fields})});
      const value = await response.json();
      if (!panelCurrent(panel) || requestSerial !== serial || document.hidden) {
        if (active === panel && !panelCurrent(panel)) close(false);
        throw Object.assign(new Error('The song selection or Chat changed.'), {obsolete:true});
      }
      if (!response.ok || value?.ok !== true) throw Object.assign(new Error(response.status === 409
        ? 'This song selection changed. Refresh the original selection before exploring it again.'
        : text(value?.message || value?.error, 500) || 'Music discovery could not be checked. Try again.'), {status:response.status});
      if (!validEnvelope(value, panel)) throw Object.assign(new Error('The discovery response could not be matched to this song and Chat.'), {status:409});
      return value;
    } catch (error) {
      if (!panelCurrent(panel) || requestSerial !== serial) {
        if (active === panel && !panelCurrent(panel)) close(false);
        throw Object.assign(new Error('The music selection changed while checking.'), {obsolete:true});
      }
      if (error.name === 'AbortError') throw new Error('Music discovery did not respond in time. Try again.');
      throw error;
    } finally { clearTimeout(timer); if (panel.controller === controller) panel.controller = null; }
  }
  function failed(panel, error, retryAction) {
    if (!panelCurrent(panel)) { if (active === panel) close(false); return; }
    if (error.obsolete) return;
    if ([401, 403, 404, 409, 410].includes(error.status)) {
      unavailable(panel, error.message, true); return;
    }
    display(panel, error.message || 'Music discovery could not be checked. Try again.', true);
    panel.retry.replaceChildren(button('Try again', retryAction, 'discoveryRetry'));
  }
  function artwork(host, url) {
    const safe = safeUrl(url); if (!safe) return;
    const image = node('img', 'vp3-discovery-art'); image.src = safe; image.alt = ''; image.loading = 'lazy'; image.referrerPolicy = 'no-referrer';
    image.addEventListener('error', () => image.remove(), {once:true}); host.append(image);
  }
  function date(value, release = false) {
    if (!value || !Number.isFinite(Date.parse(value))) return '';
    return new Intl.DateTimeFormat(undefined, {year:'numeric', month:'short', day:'numeric', ...(release ? {timeZone:'UTC'} : {})}).format(new Date(value));
  }
  function duration(value) {
    if (!positive(value)) return '';
    return Math.floor(value / 60) + ':' + String(value % 60).padStart(2, '0');
  }
  function pageControls(panel, host, page, kind) {
    const cursor = kind === 'albums' ? 'albums_after' : 'tracks_after';
    const history = panel.pages[kind];
    if (history.length < 2 && !page.has_more) return;
    const actions = node('div', 'vp3-discovery-actions');
    if (history.length > 1) actions.append(button('Previous ' + kind, () => {
      if (panel.busy) return; history.pop(); panel.query[cursor] = history[history.length - 1]; void load(panel);
    }, 'discoveryPrevious' + (kind === 'albums' ? 'Albums' : 'Recordings')));
    if (page.has_more) actions.append(button('More ' + kind, () => {
      if (panel.busy) return;
      const albumOrder = kind === 'recordings' && panel.query.view === 'album';
      if (albumOrder ? history.includes(page.next_after) : page.next_after <= panel.query[cursor]) { display(panel, 'This continuation changed. Refresh this view.', true); return; }
      history.push(page.next_after); panel.query[cursor] = page.next_after; void load(panel);
    }, 'discoveryMore' + (kind === 'albums' ? 'Albums' : 'Recordings')));
    host.append(actions);
  }
  function browse(panel, view, albumId = null) {
    if (!panelCurrent(panel) || panel.busy) return;
    panel.query = {view, albums_after:0, tracks_after:0, ...(positive(albumId) ? {album_id:albumId} : {})};
    panel.pages = {albums:[0], recordings:[0]}; panel.researchCursors = [null];
    void load(panel);
  }
  function renderRead(panel, value) {
    panel.data = value; panel.body.replaceChildren(); panel.retry.replaceChildren();
    // An origin card can derive its album once; subsequent pages and refreshes
    // keep that exact album even if the original song later moves elsewhere.
    if (value.view === 'album' && value.album) panel.query.album_id = value.album.id;
    const artist = value.artist;
    panel.title.textContent = value.view === 'album' ? value.album?.title || 'Album unavailable'
      : artist?.name || 'Artist unavailable';
    panel.checked.textContent = 'Availability checked ' + date(value.checked_at);
    const identity = node('p', 'vp3-discovery-meta', artist?.kind === 'youtube_channel' ? 'YouTube channel'
      : artist?.kind === 'vp3_artist' ? 'VP3 artist' + (value.view === 'album' ? ' · ' + artist.name : '') : 'Original song selection');
    const actions = node('div', 'vp3-discovery-actions');
    if (value.view === 'album') actions.append(button('Back to artist', () => browse(panel, 'artist'), 'discoveryBackArtist'));
    if (artist?.kind === 'vp3_artist') appendLink(actions, value.view === 'album' && value.album ? 'Open album profile ↗' : 'Open artist profile ↗', value.album?.profile_url || artist.profile_url);
    if (artist?.kind === 'youtube_channel') {
      if (artist.channel_url) appendLink(actions, 'Open YouTube channel ↗', artist.channel_url, true);
      appendLink(actions, 'Open verified video ↗', artist.video_url, true);
    }
    if (!artist && value.origin.track_url) appendLink(actions, 'Open original recording ↗', value.origin.track_url);
    if (value.capabilities.ask) actions.append(button(artist?.kind === 'youtube_channel' ? 'Ask about this channel' : 'Ask about this artist', () => void ask(panel), 'discoveryAsk'));
    if (value.capabilities.research) actions.append(button('Earlier research', () => {
      panel.researchCursors = [null]; void research(panel);
    }, 'discoveryResearch'));
    panel.body.append(identity, actions);
    if (value.reason) panel.body.append(node('p', 'vp3-discovery-note', value.reason));
    if (artist?.kind !== 'vp3_artist' || value.status !== 'available') return;
    if (value.view === 'artist') {
      const section = node('section', 'vp3-discovery-section'); section.dataset.discoveryAlbums = '';
      section.append(node('h5', '', 'Albums'));
      const list = node('ul', 'vp3-discovery-list');
      for (const album of value.albums.items) {
        const row = node('li', 'vp3-discovery-row'); row.dataset.discoveryAlbumId = String(album.id); artwork(row, album.cover_url);
        const details = node('div', 'vp3-discovery-details'); details.append(node('strong', '', album.title));
        if (album.release_date) details.append(node('span', 'vp3-discovery-meta', 'Released ' + date(album.release_date, true)));
        details.append(button('View album', () => browse(panel, 'album', album.id), 'discoveryViewAlbum'));
        row.append(details); list.append(row);
      }
      section.append(list);
      if (!value.albums.items.length) section.append(node('p', 'vp3-discovery-note', value.albums.has_more ? 'No available albums in this group. Continue to check more albums.' : 'No published albums are currently available.'));
      pageControls(panel, section, value.albums, 'albums'); panel.body.append(section);
    } else if (value.album?.release_date) panel.body.append(node('p', 'vp3-discovery-meta', 'Released ' + date(value.album.release_date, true)));
    const section = node('section', 'vp3-discovery-section'); section.dataset.discoveryRecordings = '';
    section.append(node('h5', '', value.view === 'album' ? 'Album recordings' : 'Recordings'));
    const list = node('ul', 'vp3-discovery-list');
    for (const recording of value.recordings.items) {
      const row = node('li', 'vp3-discovery-row'); row.dataset.discoveryTrackId = String(recording.catalog_track_id); artwork(row, recording.cover_url);
      const details = node('div', 'vp3-discovery-details');
      details.append(node('strong', '', (value.view === 'album' && positive(recording.track_number) ? recording.track_number + '. ' : '') + recording.title));
      const meta = [recording.album?.title, recording.genre, duration(recording.duration_seconds)].filter(Boolean).join(' · ');
      if (meta) details.append(node('span', 'vp3-discovery-meta', meta));
      if (!recording.available) details.append(node('p', 'vp3-discovery-note', recording.reason || 'This recording is currently unavailable.'));
      const controls = node('div', 'vp3-discovery-actions');
      const play = button('Play', () => void playRecording(panel, recording, row), 'discoveryPlay'); play.setAttribute('aria-label', 'Play ' + recording.title);
      play.dataset.discoveryDisabled = String(!recording.available || !hex(recording.native_revision, 64) || !value.capabilities.play);
      play.disabled = play.dataset.discoveryDisabled === 'true'; controls.append(play);
      appendLink(controls, 'Open recording ↗', recording.profile_url);
      details.append(controls); row.append(details); list.append(row);
    }
    section.append(list);
    if (!value.recordings.items.length) section.append(node('p', 'vp3-discovery-note', value.recordings.has_more ? 'No available recordings in this group. Continue to check more recordings.' : 'No published recordings are currently available.'));
    pageControls(panel, section, value.recordings, 'recordings'); panel.body.append(section);
  }
  async function load(panel) {
    if (!panelCurrent(panel)) return;
    const observedInteraction = interaction;
    const query = copy(panel.query); panel.view = 'read'; panel.data = null; panel.body.replaceChildren(); panel.retry.replaceChildren();
    const busyGeneration = setBusy(panel, true); display(panel, 'Checking the artist and current music…');
    try {
      const value = await request(panel, 'read', query);
      if (!panelCurrent(panel)) return;
      if (!validRead(value) || value.view !== query.view || positive(query.album_id) && value.album && value.album.id !== query.album_id) throw new Error('This music view could not be confirmed. Try again.');
      renderRead(panel, value); display(panel, '');
    } catch (error) { failed(panel, error, () => void load(panel)); }
    finally { if (panel.busyGeneration === busyGeneration) { setBusy(panel, false, busyGeneration); reveal(panel, observedInteraction); } }
  }
  async function playRecording(panel, recording, row) {
    if (!panelCurrent(panel) || panel.busy || !recording.available || !hex(recording.native_revision, 64)) return;
    const observedInteraction = interaction;
    panel.retry.replaceChildren(); const busyGeneration = setBusy(panel, true); display(panel, 'Opening this recording in Player…');
    try {
      const fields = {catalog_track_id:recording.catalog_track_id, native_revision:recording.native_revision,
        ...(panel.query.view === 'album' && panel.data?.album ? {album_id:panel.data.album.id} : {})};
      const value = await request(panel, 'play', fields);
      if (!validRecording(value.item) || value.item.catalog_track_id !== recording.catalog_track_id
          || value.item.native_revision !== recording.native_revision || !value.item.available
          || value.media_playback?.track_id !== Number(value.item.source_id)
          || typeof window.STONEFELLOW_CHAT_CONTINUITY?.applyMediaPlayback !== 'function') throw new Error('This recording could not be opened in Player. Refresh its availability.');
      let blocked = false;
      const playSerial = panel.requestSerial;
      const accepted = await window.STONEFELLOW_CHAT_CONTINUITY.applyMediaPlayback(value.media_playback,
        panel.record.host.closest('.message') || panel.record.host, {
          musicChat:true, current:() => panelCurrent(panel) && panel.requestSerial === playSerial && !document.hidden,
          onState:state => { if (state === 'blocked') { blocked = true; display(panel, 'Use Play in Player to start this recording.'); } }
        });
      if (!panelCurrent(panel)) return;
      if (!accepted) throw new Error('Player could not open this recording. Try Play again.');
      display(panel, blocked ? 'Recording ready in Player. Use Play there to start it.' : 'Recording opened in Player.');
      for (const old of panel.root.querySelectorAll('[data-discovery-playback-status]')) old.remove();
      const feedback = node('div', 'vp3-discovery-playback-status'); feedback.dataset.discoveryPlaybackStatus = '';
      feedback.append(node('p', 'vp3-discovery-note', blocked ? 'Ready in Player. Use Play there to start.' : 'Opened in Player.'));
      feedback.append(button('Show Player', () => {
        if (panelCurrent(panel)) window.STONEFELLOW_CHAT_CONTINUITY?.showPlayerView?.();
      }, 'discoveryShowPlayer'));
      const details = row?.querySelector('.vp3-discovery-details');
      if (details?.isConnected) details.append(feedback); else panel.retry.replaceChildren(feedback);
    } catch (error) { failed(panel, error, () => void playRecording(panel, recording, row)); reveal(panel, observedInteraction); }
    finally { setBusy(panel, false, busyGeneration); }
  }
  async function ask(panel) {
    if (!panelCurrent(panel) || panel.busy) return;
    const observedInteraction = interaction;
    panel.retry.replaceChildren(); const busyGeneration = setBusy(panel, true); display(panel, 'Preparing a question from this source…');
    try {
      const value = await request(panel, 'prompt');
      if (value.requires_send !== true || !nullableText(value.draft, 8000) || !nullableText(value.reason)) throw new Error('A question could not be prepared. Try again.');
      if (!value.draft) { display(panel, value.reason || 'This song has no verified artist identity to ask about.', true); return; }
      let question = value.draft;
      const publicSource = value.artist?.kind === 'vp3_artist' ? safeUrl(value.artist.profile_url) : '';
      if (publicSource && !question.includes(publicSource)) question += '\n\nPublic artist source: ' + publicSource;
      if (question.length > 8000) throw new Error('This question is too long to stage. Open the artist profile and ask in Chat.');
      const staged = window.STONEFELLOW_CHAT_CONTINUITY?.stageSpecialistPrompt?.(question, value.conversation_id) === true;
      if (staged) display(panel, 'Question ready in Chat. Review it, then Send.');
      else {
        display(panel, 'Your current Chat draft is kept. Send or clear it, then add this question.');
        const draft = node('p', 'vp3-discovery-draft', question); draft.dataset.discoveryDraft = '';
        panel.retry.replaceChildren(draft, button('Add this question to Chat', () => void ask(panel), 'discoveryUseQuestion'));
        reveal(panel, observedInteraction);
      }
    } catch (error) { failed(panel, error, () => void ask(panel)); }
    finally { setBusy(panel, false, busyGeneration); }
  }
  function researchReference(value) {
    if (['initiative', 'chat', 'reminder'].includes(value?.kind)) {
      const key = {initiative:'run_id', chat:'message_id', reminder:'reminder_id'}[value.kind];
      if (positive(value[key])) return {kind:value.kind, [key]:value[key]};
    }
    return value?.kind === 'saved' && hex(value.id, 32) ? {kind:'saved', id:value.id} : null;
  }
  function validResearch(value, panel) {
    return value?.protocol === 'vp3_media_research_v1' && scopeCurrent(value)
      && value.conversation_id === panel.record.payload.conversation_id && value.kind === 'artist'
      && researchReference(value.reference) && hex(value.result_hash, 64) && string(value.title, 240)
      && string(value.body, 50000) && string(value.checked_at, 40) && Number.isFinite(Date.parse(value.checked_at))
      && Array.isArray(value.sources) && value.sources.length <= 6;
  }
  async function research(panel) {
    if (!panelCurrent(panel)) return;
    const observedInteraction = interaction;
    panel.view = 'research'; panel.data = null; panel.body.replaceChildren(); panel.retry.replaceChildren();
    panel.title.textContent = 'Earlier artist research'; const busyGeneration = setBusy(panel, true); display(panel, 'Checking available research for this artist…');
    try {
      const cursor = panel.researchCursors[panel.researchCursors.length - 1];
      const value = await request(panel, 'research', cursor ? {cursor} : {});
      if (!Array.isArray(value.items) || value.items.length > 20 || !value.items.every(item => validResearch(item, panel))
          || typeof value.has_more !== 'boolean' || !nonnegative(value.scanned) || value.scanned > 20
          || value.has_more && (!string(value.next_cursor, 8192) || !value.next_cursor || value.next_cursor === cursor)
          || !nullableText(value.reason)) throw new Error('Earlier research could not be confirmed. Try again.');
      panel.title.textContent = 'Earlier research' + (value.artist?.name ? ' · ' + value.artist.name : '');
      panel.checked.textContent = 'Availability checked ' + date(value.checked_at);
      const top = node('div', 'vp3-discovery-actions');
      top.append(button('Back to artist', () => browse(panel, 'artist'), 'discoveryBackArtist')); panel.body.append(top);
      const list = node('ul', 'vp3-discovery-list');
      for (const result of value.items) {
        const row = node('li', 'vp3-discovery-research'); row.dataset.discoveryResearchResult = '';
        row.append(node('strong', '', result.title));
        const days = Math.max(0, Math.floor((Date.now() - Date.parse(result.checked_at)) / 86400000));
        row.append(node('p', 'vp3-discovery-meta', 'Researched ' + date(result.checked_at) + ' · '
          + (days === 0 ? 'today' : days === 1 ? '1 day ago' : days + ' days ago')
          + ' · ' + result.sources.length + (result.sources.length === 1 ? ' source' : ' sources')));
        row.append(node('p', 'vp3-discovery-note', result.body.slice(0, 240) + (result.body.length > 240 ? '…' : '')));
        const actions = node('div', 'vp3-discovery-actions');
        actions.append(button('Open research', async () => {
          if (!panelCurrent(panel) || panel.busy) return;
          if (typeof window.VP3MediaResearchV1?.openResult !== 'function') { display(panel, 'The research reader is unavailable. Reload Chat and try again.', true); return; }
          const readerGeneration = setBusy(panel, true);
          try {
            const opened = await window.VP3MediaResearchV1.openResult(researchReference(result.reference), {resultHash:result.result_hash});
            if (opened === false) display(panel, 'The result could not be opened. Finish the current Chat turn, then try again.', true);
          } catch (_) { display(panel, 'The result could not be opened. Try again.', true); }
          finally { setBusy(panel, false, readerGeneration); }
        }, 'discoveryOpenResearch'));
        if (result.saved?.saved === true) actions.append(node('span', 'vp3-discovery-meta', 'Saved for later'));
        row.append(actions); list.append(row);
      }
      panel.body.append(list);
      if (!value.items.length) panel.body.append(node('p', 'vp3-discovery-note', value.reason || 'No earlier research is currently available for this artist.'));
      const pages = node('div', 'vp3-discovery-actions');
      if (panel.researchCursors.length > 1) pages.append(button('Previous research', () => { panel.researchCursors.pop(); void research(panel); }, 'discoveryPreviousResearch'));
      if (value.has_more) pages.append(button('More research', () => { panel.researchCursors.push(value.next_cursor); void research(panel); }, 'discoveryMoreResearch'));
      panel.body.append(pages); display(panel, '');
    } catch (error) { failed(panel, error, () => void research(panel)); }
    finally { if (panel.busyGeneration === busyGeneration) { setBusy(panel, false, busyGeneration); reveal(panel, observedInteraction); } }
  }
  function open(record, view, opener) {
    if (!current(record) || document.hidden) return false;
    close(false);
    const root = node('section', 'vp3-music-discovery'); root.dataset.musicDiscovery = '';
    const heading = node('header', 'vp3-discovery-heading');
    const title = node('h4', '', view === 'album' ? 'Album' : record.item.source === 'youtube' ? 'YouTube channel' : 'Artist'); title.tabIndex = -1;
    title.id = 'vp3DiscoveryTitle-' + (++serial); root.setAttribute('aria-labelledby', title.id);
    const controls = node('div', 'vp3-discovery-actions');
    const panel = {root, title, record, opener, selection:copy(record.selection), body:node('div', 'vp3-discovery-body'),
      status:node('p', 'vp3-discovery-status'), checked:node('p', 'vp3-discovery-meta'), retry:node('div', 'vp3-discovery-retry'),
      query:{view, albums_after:0, tracks_after:0}, pages:{albums:[0], recordings:[0]}, researchCursors:[null], busy:false, busyGeneration:0, view:'read', data:null};
    controls.append(button('Refresh discovery', () => panel.view === 'research' ? void research(panel) : void load(panel), 'discoveryRefresh'),
      button('Back to song', () => close(), 'discoveryClose'));
    heading.append(title, controls); panel.status.setAttribute('role', 'status');
    root.append(node('p', 'vp3-discovery-origin', 'From ' + text(record.item.title)), heading, panel.checked, panel.status, panel.retry, panel.body);
    record.host.append(root); active = panel; opener.setAttribute('aria-expanded', 'true');
    reveal(panel, interaction); void load(panel); return true;
  }
  function attachItem(host, {payload, item, selection:chosen, current:isCurrent, getSelection, onUnavailable} = {}) {
    const selected = selection(chosen);
    if (!host || !scopeCurrent(payload) || !selected || !item?.available || !['vp3', 'youtube'].includes(item.source)) return null;
    const old = attached.get(host);
    if (old?.controls.isConnected) return old;
    const controls = node('div', 'vp3-discovery-entry'); controls.setAttribute('aria-label', 'Explore this song');
    const record = {host, controls, payload, item, selection:selected, isCurrent, getSelection, onUnavailable,
      scope:{owner_user_id:payload.owner_user_id, agent_id:payload.agent_id, conversation_id:payload.conversation_id}};
    const explore = button(item.source === 'youtube' ? 'Explore channel' : 'Explore artist', () => open(record, 'artist', explore), 'discoveryExplore');
    explore.setAttribute('aria-expanded', 'false'); controls.append(explore);
    if (item.source === 'vp3') {
      const album = button('View album', () => open(record, 'album', album), 'discoveryAlbum'); album.setAttribute('aria-expanded', 'false'); controls.append(album);
    }
    host.append(controls); records.add(record); attached.set(host, record);
    // Music rows are assembled before the containing list joins the document.
    queueMicrotask(() => {
      for (const stale of records) if (!stale.host.isConnected) { records.delete(stale); if (active?.record === stale) close(false); }
    });
    return record;
  }
  function rebindItem(host, {payload, item, selection:chosen} = {}) {
    const record = attached.get(host), selected = selection(chosen);
    if (!record || !scopeCurrent(payload) || !selected || !item?.available
        || !['owner_user_id', 'agent_id', 'conversation_id'].every(key => payload[key] === record.scope[key])
        || item.source !== record.item.source || item.source_id !== record.item.source_id) {
      if (record && active?.record === record) close(false);
      if (record) { record.controls.remove(); records.delete(record); attached.delete(host); }
      return false;
    }
    const changed = selectionKey(record.selection) !== selectionKey(selected);
    record.payload = payload; record.item = item; record.selection = selected;
    if (changed && active?.record === record) {
      // An acknowledged saved-session checkpoint can move the same song's
      // revision/index while it plays. Keep its already reviewed discovery;
      // future explicit actions resolve the new exact selector afresh.
      const panel = active, hadRequest = Boolean(panel.controller);
      panel.selection = copy(selected); serial += 1; panel.controller?.abort();
      if (hadRequest) {
        setBusy(panel, false);
        display(panel, 'The listening session updated. Refresh discovery to continue checking this song.');
      }
    }
    return true;
  }
  function clear() {
    close(false);
    for (const record of records) { record.controls.remove(); attached.delete(record.host); }
    records.clear();
  }
  for (const event of ['stonefellow:chat-context-changing', 'vp3:participant-selection-changed', 'pagehide']) window.addEventListener(event, clear);
  for (const event of ['pointerdown', 'keydown', 'wheel', 'touchstart']) document.addEventListener(event, () => { interaction += 1; }, {capture:true, passive:true});
  document.addEventListener('visibilitychange', () => { if (document.hidden) close(false); });
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && active?.root.contains(document.activeElement)) { event.preventDefault(); close(); } });
  window.VP3_MUSIC_DISCOVERY_V1 = Object.freeze({attachItem, rebindItem, close});
})();
