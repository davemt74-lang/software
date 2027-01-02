(() => {
  'use strict';

  const config = window.VP3_FOURBAG_V1;
  const rail = window.VP3ChatSpecialists;
  const thread = document.getElementById('chatThread');
  if (!config?.endpoint || !config.csrf || !rail || !thread || document.getElementById('vp3FourbagDialog')) return;

  const continuity = () => window.STONEFELLOW_CHAT_CONTINUITY;
  const owner = config.ownerId, agent = config.agentId;
  let participant = 0, suspended = false, revoked = false, away = false;
  let connected = config.connected === true;
  const activeSites = state => state?.ready === true && state.specialists?.some(
    entry => entry.id === 'connected-sites' && entry.active === true && entry.rail_visible === true);
  const initialRoster = window.VP3SpecialistManagement?.snapshot?.();
  let sitesVisible = !initialRoster || activeSites(initialRoster.state);
  let current = null, card = null, opener = null, request = null, timer, recovered = 0;
  let intersecting = false, scopeId = null;
  const number = new Intl.NumberFormat(undefined, {maximumFractionDigits:1});
  const actions = {message:'Message', invite:'Invitation', schedule:'Schedule game', rsvp:'RSVP', presence:'Presence', register:'Registration'};
  const statuses = {pending:'Pending approval', completed:'Completed', declined:'Declined', cancelled:'Cancelled', expired:'Expired'};

  function node(tag, className, text) {
    const el = document.createElement(tag);
    if (className) el.className = 'vp3-fb-' + className;
    if (text != null) el.textContent = String(text);
    return el;
  }
  function button(label, action, handler) {
    const el = node('button', action, label);
    el.type = 'button';
    el.setAttribute('data-fourbag-' + action, '');
    el.addEventListener('click', handler);
    return el;
  }
  function link(label, href) {
    const el = node('a', 'link', label);
    el.href = href;
    el.target = '_blank';
    el.rel = 'noopener noreferrer';
    return el;
  }
  function timestamp(seconds, short = false) {
    const date = new Date(seconds * 1000);
    if (!seconds || !Number.isFinite(+date)) return '';
    return date.toLocaleString(undefined, {month:short ? undefined : 'short', day:short ? undefined : 'numeric',
      hour:'numeric', minute:'2-digit'});
  }
  function playerView(data, detail) {
    const body = node('div', 'summary');
    const head = node('div', 'head');
    const player = data.player;
    const name = String(player?.name || 'Fourbag player');
    const portrait = node('div', 'portrait');
    portrait.setAttribute('aria-hidden', 'true');
    const canvas = node('canvas');
    canvas.width = 192;
    canvas.height = 256;
    portrait.textContent = name.trim().split(/\s+/).slice(0,2).map(word => Array.from(word)[0]).join('').toUpperCase();
    canvas.dataset.initials = portrait.textContent;
    if (player?.character && window.VP3FourbagCharacter?.paint(canvas, player.character)) portrait.replaceChildren(canvas);
    const identity = node('div', 'identity');
    identity.append(node('span', 'eyebrow', 'Fourbag'), node('strong', 'player', name),
      node('span', 'connected', 'Connected'));
    const time = timestamp(data.updated_at, true);
    if (time) identity.append(node('span', 'time', 'Updated ' + time));
    head.append(portrait, identity);
    body.append(head);

    const stats = data.stats;
    if (stats && data.results_allowed) {
      const grid = node('dl', 'stats');
      grid.setAttribute('data-fourbag-stats', '');
      for (const [label,value] of [['Games',stats.games], ['Wins',stats.wins], ['Points',stats.points],
        ['Hit rate',stats.hits_pct], ['Ties',stats.ties], ['Throws',stats.throws]]) {
        if (!Number.isFinite(value) || (!detail && grid.childElementCount >= 4)) continue;
        const cell = node('div');
        cell.append(node('dt', '', label), node('dd', '', number.format(value) + (label === 'Hit rate' ? '%' : '')));
        grid.append(cell);
      }
      body.append(grid);
      if (detail && stats.ranks?.length) {
        body.append(node('h3', 'heading', 'Rankings'));
        for (const rank of stats.ranks) {
          const line = node('div', 'row');
          line.append(node('span', '', rank.mode), node('strong', '', '#' + rank.rank));
          body.append(line);
        }
      }
      if (stats.recent?.length) {
        body.append(node('h3', 'heading', detail ? 'Recent games' : 'Last game'));
        for (const game of stats.recent.slice(0,detail ? 5 : 1)) {
          const line = node('div', 'row');
          const hits = Number.isFinite(game.hits) && Number.isFinite(game.bags) ? ' · ' + game.hits + '/' + game.bags + ' hits' : '';
          line.append(node('span', '', game.mode), node('strong', '', [game.outcome,
            Number.isFinite(game.points) ? number.format(game.points) + ' pts' : ''].filter(Boolean).join(' · ') + hits));
          body.append(line);
        }
      }
    } else {
      body.append(node('p', 'note', data.results_allowed ? 'Stats are temporarily unavailable.' : 'Allow results in Fourbag Connect to see your stats.'));
    }

    const activity = node('section', 'activity');
    activity.setAttribute('data-fourbag-activity', '');
    activity.append(node('h3', 'heading', 'Agent activity'));
    const entries = Array.isArray(data.activity) ? data.activity : [];
    if (!entries.length) activity.append(node('p', 'note', data.partial ? 'Activity is temporarily unavailable.' : 'No recent actions.'));
    for (const item of entries.slice(0,detail ? 12 : 2)) {
      const line = node('div', 'row');
      const description = node('div','', actions[item.action] || 'Action');
      description.append(node('small', 'time', timestamp(item.at)));
      const badge = node('span', 'badge', statuses[item.status] || 'Unknown');
      badge.dataset.status = item.status;
      line.append(description, badge);
      activity.append(line);
    }
    body.append(activity);
    if (data.partial) body.append(node('p', 'note', 'Some updates are unavailable. Refresh to check again.'));
    return body;
  }

  const dialog = node('dialog','dialog');
  dialog.id = 'vp3FourbagDialog';
  dialog.setAttribute('aria-labelledby', 'vp3FourbagTitle');
  const bar = node('div', 'bar');
  const title = node('h2', '', 'Fourbag');
  title.id = 'vp3FourbagTitle';
  const refresh = button('Refresh', 'refresh', () => sync());
  const close = button('×', 'close', () => dialog.close());
  close.setAttribute('aria-label', 'Close Fourbag');
  bar.append(title, refresh, close);
  const content = node('div', 'content');
  const notice = node('div', 'notice');
  notice.setAttribute('role', 'status');
  dialog.append(bar, notice, content);
  document.body.append(dialog);
  const launcher = () => document.querySelector('[data-chat-specialist="fourbag"]');
  function publish() {
    if (!sitesVisible) return;
    rail.update('fourbag',{type:'fourbag',label:'Fourbag',presence:true,inline:false,keepLauncher:true,
      state:'idle',status:connected ? 'Player connected' : 'Player connection',
      detail:'Check your player, game results and agent activity.',viewLabel:'Open Fourbag',onView:open});
  }
  function open(trigger, focusReturn) {
    if (!sitesVisible || activeScope() === null || activeScope() !== scopeId) return false;
    opener = focusReturn || trigger || document.activeElement;
    if (!dialog.open) dialog.showModal();
    launcher()?.setAttribute('aria-expanded','true');
    drawDialog();
    void sync();
    return true;
  }
  dialog.addEventListener('click', event => {
    if (event.target !== dialog) return;
    const box = dialog.getBoundingClientRect();
    if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close();
  });
  dialog.addEventListener('close', () => {
    launcher()?.setAttribute('aria-expanded','false');
    content.replaceChildren();
    if (opener?.isConnected) opener.focus();
    opener = null;
    schedule();
  });
  function settings() {
    opener = null;
    if (dialog.open) dialog.close();
    window.VP3SpecialistManagement?.open?.('connected-sites');
  }
  function drawDialog() {
    if (!dialog.open) return;
    content.replaceChildren();
    const nav = node('div', 'nav');
    if (current?.linked && current.enabled && current.player) {
      content.append(playerView(current,true));
      nav.append(link('Review in Fourbag ↗︎',config.fourbagUrl));
    } else if (current) {
      const help = {paused:'Resume this player in Connections.',off:'Connect a player to see stats, game results and agent activity.',
        expired:'Reconnect your Fourbag player to get updates.', unavailable:'Fourbag is temporarily unavailable.'};
      content.append(node('p','note', current.enabled === false && current.linked
        ? 'Enable Connected Sites to use the Fourbag specialist.' : help[current.state] || help.unavailable));
      if (current.linked && current.enabled === false && window.VP3SpecialistManagement?.open) {
        nav.append(button('Connected Sites settings','settings',settings));
      }
    }
    nav.append(link(current?.state === 'off' ? 'Connect player ↗︎' : 'Manage connection ↗︎', config.manageUrl));
    content.append(nav);
  }

  // Only the server identifies the persisted assistant post for the current link.
  const observer = new IntersectionObserver(entries => {
    for (const entry of entries) if (entry.target === card) intersecting = entry.isIntersecting;
    schedule();
  });
  function removeCard() {
    if (!card) return;
    observer.unobserve(card);
    card.remove();
    card = null;
    intersecting = false;
  }
  function drawCard(update = false) {
    const feed = current?.feed, cid = activeScope();
    if (!current?.linked || current.state !== 'linked' || (current.enabled && !current.player) || !feed || cid !== scopeId || cid == null ||
        feed.agent_id !== agent || feed.conversation_id !== cid || !Number.isSafeInteger(feed.message_id) || feed.message_id < 1) {
      removeCard();
      return;
    }
    const host = thread.querySelector('.message.assistant[data-chat-message-role="assistant"][data-chat-conversation-id="' +
      cid + '"][data-chat-message-id="' + feed.message_id + '"] .message-body');
    if (!host) {
      removeCard();
      if (recovered !== feed.message_id && continuity()?.recoverSavedPost) {
        recovered = feed.message_id;
        continuity().recoverSavedPost(cid, feed.message_id).then(ok => { if (ok) drawCard(); }).catch(() => {});
      }
      return;
    }
    if (card?.parentElement !== host || card.dataset.enabled !== String(current.enabled)) {
      removeCard();
      card = node('section','card');
      card.setAttribute('data-fourbag-card','');
      card.setAttribute('aria-label','Fourbag player');
      card.dataset.enabled = String(current.enabled);
      if (current.enabled) {
        const view = button('Open Fourbag', 'open', event => open(event.currentTarget));
        view.setAttribute('aria-haspopup','dialog');
        view.setAttribute('aria-controls',dialog.id);
        card.append(playerView(current,false), view);
      } else {
        card.append(node('p','note','Enable Connected Sites to see your Fourbag player and stats.'),
          button('Connected Sites settings','settings',settings));
      }
      host.append(card);
      observer.observe(card);
    } else if (update && current.enabled) card.firstElementChild.replaceWith(playerView(current,false));
  }
  function schedule() {
    clearTimeout(timer);
    if (connected && sitesVisible && current?.enabled !== false && !away && !document.hidden && (dialog.open || (card?.isConnected && intersecting))) {
      timer = setTimeout(() => sync(),45000);
    }
  }
  function activeScope() {
    const chat = window.STONEFELLOW_CHAT, context = continuity();
    if (suspended || revoked || participant || window.VP3ParticipantContinuity?.selectedContext?.()
      || !context || context.isPrivateOwner?.() === false || context.isRestoring?.() || context.isReady?.() === false
      || Number(chat?.userId) !== owner || Number(chat?.agentId || 0) !== agent
      || context.agentId?.() !== agent) return null;
    const id = context.conversationId();
    return Number.isSafeInteger(id) && id >= 0 ? id : null;
  }
  function clear() {
    clearTimeout(timer);
    request?.abort();
    request = null;
    current = null;
    removeCard();
    content.replaceChildren();
    notice.textContent = '';
    refresh.disabled = false;
  }
  function reset() {
    clear();
    if (dialog.open) {
      opener = null;
      dialog.close();
    }
    rail.remove('fourbag');
    scopeId = null;
    recovered = 0;
  }
  async function sync() {
    const cid = activeScope();
    if (cid == null || cid !== scopeId || away || document.hidden || request) return;
    clearTimeout(timer);
    const token = request = new AbortController();
    refresh.disabled = true;
    notice.textContent = 'Checking Fourbag…';
    try {
      const response = await fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',
        signal:token.signal, body:new URLSearchParams({action:'sync',csrf_token:config.csrf,owner_id:owner,agent_id:agent,conversation_id:cid})});
      if ([401,403,419].includes(response.status)) {
        if (request === token) reset();
        return;
      }
      const data = await response.json();
      if (request !== token) return;
      if (cid !== activeScope()) { reset(); return; }
      if (!response.ok || data?.ok !== true || data.owner_id !== owner || data.agent_id !== agent || data.conversation_id !== cid) {
        throw new Error('Could not verify player.');
      }
      if (!sitesVisible && data.enabled !== false) return;
      connected = data.linked === true && data.state === 'linked';
      current = connected && data.enabled === true ? data
        : {linked:connected, state:data.state, enabled:data.enabled === true, feed:connected ? data.feed : null};
      publish();
      notice.textContent = '';
      drawDialog();
      drawCard(true);
    } catch {
      if (request !== token) return;
      current = null;
      removeCard();
      notice.textContent = 'Unable to check Fourbag. Refresh to try again.';
      drawDialog();
    } finally {
      if (request === token) {
        refresh.disabled = false;
        request = null;
        schedule();
      }
    }
  }
  function enter() {
    const id = activeScope();
    if (id === scopeId) return;
    reset();
    if (id == null) return;
    scopeId = id;
    publish();
    if (connected) void sync();
  }
  function revalidate() {
    if (activeScope() !== scopeId) return enter();
    clear();
    void sync();
  }
  function pause() {
    away = true;
    clear();
  }
  function resume() {
    if (document.hidden || !away) return;
    away = false;
    revalidate();
  }
  window.addEventListener('vp3:chat-context-ready',enter);
  window.addEventListener('vp3:chat-conversation-bound',enter);
  window.addEventListener('stonefellow:chat-context-changing',reset);
  window.addEventListener('vp3:chat-access-changed',() => { revoked = true; reset(); });
  window.addEventListener('vp3:participant-selection-changed',enter);
  window.addEventListener('vp3:participant-task-context',event => { participant = Number(event.detail?.participant_id)||0; enter(); });
  window.addEventListener('vp3:fourbag-player-changed',revalidate);
  window.addEventListener('vp3:chat-history-updated',() => drawCard());
  window.addEventListener('vp3:chat-message-persisted',event => {
    if (current?.feed && Number(event.detail?.element?.dataset.chatMessageId) === current.feed.message_id) queueMicrotask(() => drawCard());
  });
  window.addEventListener('vp3:specialist-management-updated',event => {
    if (event.detail?.ownerBinding !== window.STONEFELLOW_SPECIALIST_MANAGEMENT?.ownerBinding) return;
    const visible = activeSites(event.detail?.state);
    if (visible !== sitesVisible) {
      sitesVisible = visible;
      reset();
      enter();
    }
  });
  window.addEventListener('pagehide',() => { suspended = true; reset(); });
  window.addEventListener('pageshow',() => { suspended = false; away = false; enter(); });
  window.addEventListener('blur',pause);
  window.addEventListener('focus',resume);
  document.addEventListener('visibilitychange',() => document.hidden ? pause() : resume());
  enter();
})();
