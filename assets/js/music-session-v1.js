(() => {
  'use strict';

  const config = window.VP3_MUSIC_SESSION_V1_CONFIG || {};
  const idPattern = /^[a-f0-9]{32}$/;
  const panels = new Set();
  const attached = new WeakMap();
  const checkpoints = new WeakMap();
  let generation = 0;
  let observed = null;
  let desired = null;
  let pending = null;
  let busy = false;
  let conflict = false;
  let suspended = false;
  let reading = null;
  let timer = null;
  let notice = '';
  let mapping = new Map();
  let savedFingerprint = '';
  let acknowledgedQueue = '';

  const text = (value, limit = 300) => typeof value === 'string' ? value.slice(0, limit) : '';
  const node = (tag, className = '', value = '') => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (value) element.textContent = value;
    return element;
  };
  const button = (label, action, className = '') => {
    const control = node('button', className, label);
    control.type = 'button';
    control.addEventListener('click', action);
    return control;
  };
  const conversationId = () => Number(window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()
    ?? window.STONEFELLOW_CHAT?.initialConversationId ?? 0);
  const scope = () => ({owner_user_id:Number(config.userId), agent_id:Number(config.agentId || 0), conversation_id:conversationId()});
  function currentScope(value, action = false) {
    const live = window.STONEFELLOW_CHAT || {};
    return Number.isSafeInteger(value?.owner_user_id) && value.owner_user_id > 0
      && value.owner_user_id === Number(config.userId) && value.owner_user_id === Number(live.userId)
      && Number.isSafeInteger(value.agent_id) && value.agent_id === Number(config.agentId || 0)
      && value.agent_id === Number(live.agentId || 0)
      && Number.isSafeInteger(value.conversation_id) && value.conversation_id > 0 && value.conversation_id === conversationId()
      && String(config.csrf || '') === String(live.csrf || '')
      && !window.VP3ParticipantContinuity?.selectedContext?.() && (!action || !document.hidden);
  }
  function current(panel) {
    return panel.generation === generation && panel.card.isConnected && panels.has(panel) && currentScope(panel.scope);
  }
  function valid(payload) {
    const session = payload?.session;
    return payload?.protocol === 'vp3_music_chat_v1' && payload.version === 1 && currentScope(payload)
      && session && (session.id === null || idPattern.test(session.id || ''))
      && Number.isSafeInteger(session.revision) && session.revision >= 0
      && ['empty', 'active', 'ended'].includes(session.status)
      && Number.isSafeInteger(session.current_index) && session.current_index >= 0
      && Array.isArray(payload.items) && payload.items.length <= 100
      && (session.status !== 'active' || idPattern.test(session.id || '') && payload.items.length > 0 && session.current_index < payload.items.length)
      && typeof session.resume_available === 'boolean'
      && (session.resume_seconds === null || typeof session.resume_seconds === 'number' && Number.isFinite(session.resume_seconds) && session.resume_seconds >= 0)
      && payload.items.every(item => item && ['vp3', 'youtube'].includes(item.source)
        && typeof item.title === 'string' && item.title.length <= 300 && typeof item.available === 'boolean'
        && typeof item.source_id === 'string' && (!item.available && item.source_id === ''
          || (item.source === 'vp3' ? /^[1-9][0-9]{0,15}$/.test(item.source_id) : /^[A-Za-z0-9_-]{11}$/.test(item.source_id))));
  }
  const body = (value, action, fields) => JSON.stringify({action, csrf_token:config.csrf,
    agent_id:value.agent_id, conversation_id:value.conversation_id, ...fields});
  async function transport(value, frozen, {signal, keepalive = false} = {}) {
    if (!currentScope(value)) throw new Error('Return to your private Chat to use this listening session.');
    let endpoint;
    try { endpoint = new URL(config.endpoint, location.href); } catch { throw new Error('Listening sessions are unavailable.'); }
    if (endpoint.origin !== location.origin) throw new Error('Listening sessions are unavailable.');
    const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', signal, keepalive,
      headers:{'Content-Type':'application/json', Accept:'application/json'}, body:frozen});
    const data = await response.json();
    if (!currentScope(value)) throw new Error('The account or Chat changed.');
    if (!response.ok || data.ok !== true) {
      const error = new Error(response.status === 409
        ? 'Your listening session changed. Refresh it before continuing.'
        : text(data.error || data.message) || 'The listening session could not be confirmed.');
      error.status = response.status;
      throw error;
    }
    if (!valid(data.session)) throw new Error('The saved listening session could not be confirmed.');
    return data;
  }
  function fingerprint(snapshot) {
    return JSON.stringify([snapshot.queue_id, snapshot.entries.map(entry => entry.key), snapshot.current_index, snapshot.receipt]);
  }
  function remember(payload, own = false) {
    if (!valid(payload) || observed && payload.session.revision < observed.session.revision) return false;
    if (observed && (payload.session.id !== observed.session.id || payload.session.revision !== observed.session.revision) && !own) {
      mapping.clear();
      if (desired) conflict = true;
    }
    observed = payload;
    void renderPanels();
    return true;
  }
  async function request(value, action, fields = {}) {
    const selected = {...fields};
    if (action === 'read' && selected.session_id === null) delete selected.session_id;
    const data = await transport(value, body(value, action, selected));
    remember(data.session);
    return data;
  }
  async function read(value = scope(), {sessionId = '', explicit = false, panel = null} = {}) {
    if (!currentScope(value)) return null;
    if (reading && !sessionId) return reading;
    const epoch = generation;
    const run = (async () => {
      try {
        const data = await transport(value, body(value, 'read', sessionId ? {session_id:sessionId} : {}));
        if (epoch !== generation || !currentScope(value)) return null;
        if (panel) panel.error = '';
        if (!remember(data.session)) return observed;
        if (explicit) notice = conflict
          ? 'The current saved session is shown. Resume it, or choose Save current queue to replace it with the queue in this tab.' : '';
        void renderPanels();
        return observed;
      } catch (error) {
        if (epoch !== generation) return null;
        const message = error.message || 'The listening session could not be opened.';
        if (sessionId && [404, 410].includes(error.status) && panel) panel.error = message;
        else {
          notice = message;
          if ([401, 403, 404, 410, 419].includes(error.status)) redact();
        }
        void renderPanels();
        return null;
      }
    })();
    if (!sessionId) reading = run;
    try { return await run; } finally { if (reading === run) reading = null; }
  }
  function redact() {
    observed = null; desired = null; mapping.clear(); savedFingerprint = ''; acknowledgedQueue = ''; conflict = true;
    suspended = true;
    try {
      for (const panel of panels) {
        window.VP3_MUSIC_CHAT_V1?.detachSession?.(panel.music);
        panel.music = null; panel.content.replaceChildren();
      }
    } finally { suspended = false; }
  }
  function controls(panel) {
    if (!current(panel)) return;
    const active = observed?.session.status === 'active' && !panel.error;
    const locked = busy || Boolean(pending);
    panel.resume.hidden = panel.end.hidden = panel.saveForm.hidden = !active;
    panel.resume.textContent = active && observed.session.resume_available ? 'Resume session' : 'Play session';
    panel.resume.disabled = locked || !active || !observed.items[observed.session.current_index]?.available;
    panel.end.disabled = locked;
    panel.saveButton.disabled = locked || !active || observed.items.some(item => !item.available);
    panel.saveName.disabled = locked;
    panel.refresh.disabled = busy;
    panel.retry.hidden = !pending || busy;
    panel.retry.disabled = busy;
    panel.useQueue.hidden = !conflict || !window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
    panel.useQueue.disabled = locked;
    panel.status.textContent = notice;
    panel.status.hidden = !notice;
    panel.card.setAttribute('aria-busy', String(busy));
  }
  function positionText(payload) {
    if (payload.session.status === 'ended') return 'This listening session has ended. Your playlists, preferences and listening history are unchanged.';
    if (payload.session.status !== 'active') return 'Start a song or add songs to the queue to save a listening session.';
    const session = payload.session;
    const prefix = 'Song ' + (session.current_index + 1) + ' of ' + payload.items.length + '. ';
    if (!payload.items[session.current_index]?.available) return prefix + 'The current song is unavailable. Remove it or choose another song in this session.';
    if (!session.resume_available) return prefix + 'No confirmed resume position is available. Resume starts this song from the beginning.';
    const seconds = Math.floor(session.resume_seconds || 0);
    return prefix + 'Resume from ' + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') + '. Playback starts only when you choose Resume.';
  }
  async function renderPanel(panel) {
    if (!current(panel)) return;
    const payload = observed;
    if (panel.error) {
      suspended = true;
      try {window.VP3_MUSIC_CHAT_V1?.detachSession?.(panel.music);} finally {suspended = false;}
      panel.music = null; panel.content.replaceChildren(); panel.summary.textContent = panel.error;
      controls(panel); return;
    }
    if (!payload) {
      panel.summary.textContent = notice ? '' : 'Loading your saved listening session…';
      controls(panel);
      return;
    }
    const version = ++panel.renderRevision;
    panel.summary.textContent = positionText(payload);
    if (panel.automatic && payload.session.status !== 'active') panel.card.hidden = true;
    else panel.card.hidden = false;
    if (!panel.music) {
      const mounting = panel.mountPromise || (panel.mountPromise = window.VP3_MUSIC_CHAT_V1?.attach?.(panel.content, payload, {live:true}));
      const record = await mounting;
      if (current(panel)) panel.music = record || panel.music;
      if (panel.mountPromise === mounting) panel.mountPromise = null;
    }
    if (panel.music && current(panel)) await window.VP3_MUSIC_CHAT_V1?.updateSession?.(panel.music, payload, {checkpoint:checkpoints.get(payload)});
    if (!current(panel) || version !== panel.renderRevision) return;
    controls(panel);
  }
  async function renderPanels() {
    await Promise.all([...panels].map(panel => renderPanel(panel)));
  }
  function makePanel(host, value, automatic = false) {
    const card = node('section', 'vp3-music-session-panel');
    card.dataset.musicSession = '1'; card.setAttribute('aria-label', 'Saved listening session');
    const summary = node('p', 'vp3-music-session-summary', 'Loading your saved listening session…');
    const actions = node('div', 'vp3-music-session-actions');
    const content = node('div', 'vp3-music-session-content');
    const status = node('p', 'vp3-music-session-status'); status.setAttribute('role', 'status'); status.hidden = true;
    const panel = {card, host, content, scope:{owner_user_id:value.owner_user_id, agent_id:value.agent_id, conversation_id:value.conversation_id},
      generation, automatic, summary, status, music:null, mountPromise:null, renderRevision:0, error:''};
    panel.resume = button('Resume session', () => void resume(panel), 'vp3-music-session-primary');
    panel.refresh = button('Refresh session', () => {panel.error = ''; void read(panel.scope, {explicit:true, panel});});
    panel.end = button('End session', () => void endSession(panel));
    panel.retry = button('Retry saving session', () => void retry()); panel.retry.hidden = true;
    panel.useQueue = button('Save current queue', () => void useCurrentQueue()); panel.useQueue.hidden = true;
    actions.append(panel.resume, panel.refresh, panel.end, panel.retry, panel.useQueue);
    panel.saveForm = node('form', 'vp3-music-session-save');
    const label = node('label', '', 'Save session as a private playlist');
    panel.saveName = node('input'); panel.saveName.type = 'text'; panel.saveName.maxLength = 200;
    panel.saveName.required = true; panel.saveName.placeholder = 'Playlist name'; label.append(panel.saveName);
    panel.saveButton = node('button', '', 'Save as playlist'); panel.saveButton.type = 'submit';
    panel.saveForm.append(label, panel.saveButton);
    panel.saveForm.addEventListener('submit', event => {
      event.preventDefault();
      if (panel.saveName.value.trim()) void savePlaylist(panel, panel.saveName.value.trim());
    });
    card.append(summary, actions, status, panel.saveForm, content);
    host.append(card); panels.add(panel); controls(panel);
    return panel;
  }
  async function attach(host, payload, {live = false} = {}) {
    if (!host?.isConnected || !currentScope(payload)) return null;
    let panel = attached.get(host);
    if (!panel || !current(panel)) {
      panel = makePanel(host.querySelector('.message-body') || host, payload);
      attached.set(host, panel);
    }
    const sessionId = idPattern.test(payload.session_id || '') ? payload.session_id : '';
    const localQueue = window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
    const endLocal = live && payload.action === 'end' && payload.replayed !== true && valid(payload)
      && payload.session.status === 'ended' && observed?.session.id === payload.session.id
      && observed.session.revision < payload.session.revision && localQueue?.queue_id === acknowledgedQueue;
    if (await read(panel.scope, {sessionId, panel})) {
      if (endLocal && observed.session.id === payload.session.id && observed.session.status === 'ended'
          && window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.()?.queue_id === localQueue.queue_id) {
        desired = null; mapping.clear(); savedFingerprint = ''; acknowledgedQueue = ''; conflict = false;
        suspended = true;
        try {window.VP3_MUSIC_CHAT_V1?.stop?.();} finally {suspended = false;}
      }
      await renderPanel(panel);
    }
    else controls(panel);
    return panel;
  }
  async function openSaved(host, value = scope(), {automatic = false} = {}) {
    if (!host?.isConnected) return null;
    if (!currentScope(value)) {
      if (!automatic && !window.STONEFELLOW_CHAT_CONTINUITY?.requestMusicSession?.()) {
        window.STONEFELLOW_CHAT_CONTINUITY?.showTurnNotice?.('Open your private Chat or finish the current turn to view your listening session.');
      }
      return null;
    }
    let panel = [...panels].find(candidate => candidate.host === host && current(candidate));
    if (!panel) panel = makePanel(host, value, automatic);
    if (!automatic) panel.automatic = false;
    if (await read(panel.scope, {explicit:!automatic, panel})) await renderPanel(panel);
    else controls(panel);
    return panel;
  }
  function canonicalEntries(snapshot) {
    return snapshot.entries.map(entry => {
      const index = mapping.get(entry.key);
      return Number.isSafeInteger(index) && observed?.session.status === 'active'
        ? {kind:'session', session_id:observed.session.id, revision:observed.session.revision, index}
        : entry.selection;
    });
  }
  async function sendPending() {
    const operation = pending;
    if (!operation || busy || !currentScope(operation.scope)) return;
    busy = true; void renderPanels();
    try {
      const data = await transport(operation.scope, operation.body, {keepalive:operation.action === 'checkpoint'});
      if (operation.generation !== generation || pending !== operation) return;
      pending = null;
      const advancedElsewhere = data.session.session.revision > operation.expectedRevision + (operation.action === 'save_playlist' ? 0 : 1);
      if (operation.action === 'checkpoint' && !advancedElsewhere && data.session.session.status === 'active') {
        checkpoints.set(data.session, operation.snapshot);
      }
      remember(data.session, true);
      if (advancedElsewhere || operation.action === 'checkpoint' && data.session.session.status !== 'active') {
        conflict = true; mapping.clear();
        notice = 'Your earlier change was received, but the saved session has since changed. Refresh before making another change.';
      } else if (operation.action === 'checkpoint') {
          mapping = new Map(operation.snapshot.entries.map((entry, index) => [entry.key, index]));
          savedFingerprint = fingerprint(operation.snapshot);
          acknowledgedQueue = operation.snapshot.queue_id;
          notice = 'Listening session saved.';
      } else if (operation.action === 'end' || operation.action === 'remove') {
        desired = null; savedFingerprint = ''; acknowledgedQueue = ''; mapping.clear(); conflict = false;
        suspended = true;
        try { window.VP3_MUSIC_CHAT_V1?.stop?.(); } finally { suspended = false; }
        notice = operation.action === 'end' ? 'Listening session ended.' : 'Song removed. Choose Resume when you are ready.';
      } else if (operation.action === 'save_playlist') {
        notice = data.playlist_unavailable === true || !data.playlist
          ? 'That saved playlist is no longer available. No replacement playlist was created.'
          : 'Saved private playlist' + (data.playlist?.playlist?.title ? ' “' + text(data.playlist.playlist.title, 200) + '”' : '') + '. Open My playlists to use it.';
      }
    } catch (error) {
      if (operation.generation !== generation || pending !== operation) return;
      if (error.status && error.status < 500) {
        pending = null; conflict = true;
        notice = error.status === 409
          ? 'Another change reached your listening session. Refresh, then Resume the saved session or choose Save current queue.' : error.message;
        if ([401, 403, 404, 410, 419].includes(error.status)) redact();
      } else notice = 'The session save was not confirmed. Retry uses the same request so it cannot duplicate or restore an older change.';
    } finally {
      if (operation.generation === generation) {
        busy = false; void renderPanels();
        if (!pending && !conflict) void pump();
      }
    }
  }
  function begin(action, fields, snapshot = null) {
    const value = scope();
    if (!currentScope(value) || busy || pending || !observed) return false;
    const expectedRevision = observed.session.revision;
    const requestId = crypto.randomUUID();
    pending = {action, generation, scope:value, expectedRevision, snapshot,
      body:body(value, action, {expected_revision:expectedRevision, request_id:requestId, ...fields})};
    void sendPending();
    return true;
  }
  async function pump() {
    if (suspended || busy || pending || conflict || !desired) return;
    const latest = window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
    if (latest?.queue_id === desired.queue_id) desired = latest;
    const snapshot = desired;
    const value = {...snapshot.scope, owner_user_id:snapshot.owner_user_id};
    if (!currentScope(value)) return;
    if (!observed && !await read(value)) return;
    if (snapshot !== desired || conflict || busy || pending) return;
    if (fingerprint(snapshot) === savedFingerprint) return;
    begin('checkpoint', {entries:canonicalEntries(snapshot), current_index:snapshot.current_index, receipt:snapshot.receipt || null}, snapshot);
  }
  function observeQueue(snapshot) {
    if (suspended || !snapshot || !Array.isArray(snapshot.entries) || !snapshot.entries.length || snapshot.entries.length > 100) return;
    const value = {...snapshot.scope, owner_user_id:snapshot.owner_user_id};
    if (!currentScope(value)) return;
    desired = snapshot;
    if (timer === null) timer = setInterval(() => {
      const latest = window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
      if (latest) observeQueue(latest);
    }, 10000);
    void pump();
  }
  async function retry() {
    if (pending && !busy) await sendPending();
  }
  async function useCurrentQueue() {
    if (busy || pending || !currentScope(scope(), true)) return;
    if (!await read(scope())) return;
    const snapshot = window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
    if (!snapshot) {
      desired = null; mapping.clear(); savedFingerprint = ''; acknowledgedQueue = '';
      notice = 'The saved song selection changed or was removed, so the earlier queue cannot be saved as it was. Review the current session and choose Resume, or select the songs again.';
      void renderPanels();
      return;
    }
    desired = snapshot; conflict = false; mapping.clear(); savedFingerprint = ''; notice = '';
    await pump();
  }
  async function resume(panel) {
    if (!current(panel) || busy || pending || !currentScope(panel.scope, true)) return;
    desired = null; mapping.clear(); savedFingerprint = ''; conflict = false;
    const payload = await read(panel.scope);
    if (!payload || !current(panel) || payload.session.status !== 'active') return;
    await renderPanel(panel);
    if (!current(panel)) return;
    const started = await window.VP3_MUSIC_CHAT_V1?.resumeSession?.(panel.music);
    if (!started) { notice = 'The current song could not be resumed. Refresh or choose another song in the session.'; controls(panel); }
  }
  async function endSession(panel) {
    if (!current(panel) || !currentScope(panel.scope, true) || observed?.session.status !== 'active') return;
    begin('end', {session_id:observed.session.id});
  }
  function removeItem(payload, index) {
    if (!valid(payload) || !currentScope(payload, true) || !observed || payload.session.id !== observed.session.id
        || payload.session.revision !== observed.session.revision || !Number.isSafeInteger(index) || !payload.items[index]) return;
    begin('remove', {session_id:payload.session.id, index});
  }
  async function savePlaylist(panel, title) {
    if (!current(panel) || !currentScope(panel.scope, true) || observed?.session.status !== 'active') return;
    begin('save_playlist', {session_id:observed.session.id, title});
  }
  function clear() {
    generation += 1;
    suspended = true;
    for (const panel of panels) {
      window.VP3_MUSIC_CHAT_V1?.detachSession?.(panel.music);
      panel.card.remove(); attached.delete(panel.host);
    }
    panels.clear();
    if (timer !== null) clearInterval(timer);
    timer = null; observed = desired = pending = reading = null; busy = conflict = false; notice = ''; mapping.clear(); savedFingerprint = ''; acknowledgedQueue = '';
    suspended = false;
  }
  for (const event of ['stonefellow:chat-context-changing', 'vp3:participant-selection-changed', 'pagehide']) window.addEventListener(event, clear);
  const player = document.querySelector('[data-chat-view="player"]');
  const heading = player?.querySelector('.chat-player-page-head > div');
  if (heading && !heading.querySelector('[data-music-session-open]')) {
    const open = button('Listening session', () => void openSaved(player));
    open.dataset.musicSessionOpen = ''; open.className = 'vp3-music-session-launch'; heading.append(open);
  }
  const restore = () => { if (player?.isConnected && currentScope(scope())) void openSaved(player, scope(), {automatic:true}); };
  window.addEventListener('vp3:chat-context-ready', restore);
  window.addEventListener('vp3:chat-conversation-bound', restore);
  window.addEventListener('vp3:youtube-history-changed', () => {
    const snapshot = window.VP3_MUSIC_CHAT_V1?.queueSnapshot?.();
    if (snapshot) observeQueue(snapshot);
  });
  window.VP3_MUSIC_SESSION_V1 = Object.freeze({attach, openSaved, request, observeQueue, removeItem,
    refresh:() => read(scope(), {explicit:true}), retry});
})();
