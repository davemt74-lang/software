(() => {
  'use strict';
  const cfg = window.VP3_GITHUB_WORKSPACE_V1;
  const root = document.querySelector('[data-github-workspace]');
  if (!cfg || !root) return;
  const $ = selector => root.querySelector(selector);
  const repo = $('[data-github-repository]'), cards = $('[data-github-cards]');
  const status = $('[data-github-status]'), events = $('[data-github-events]');
  const watches = $('[data-github-watches]'), health = $('[data-github-watch-health]');
  const watchHelp = $('[data-github-watch-help]'), watchMessage = $('[data-github-watch-message]');
  const endpoint = new URL(cfg.endpoint, location.href);
  if (endpoint.origin !== location.origin) return;
  const node = (tag, text, cls) => {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = String(text);
    if (cls) element.className = cls;
    return element;
  };
  const link = (text, address) => {
    const element = node('a', text);
    try {
      const parsed = new URL(address);
      if (parsed.origin !== 'https://github.com' || parsed.username || parsed.password) throw Error();
      element.href = parsed.href; element.target = '_blank'; element.rel = 'noopener noreferrer';
    } catch {}
    return element;
  };
  const date = epoch => epoch > 0 ? new Date(epoch * 1000).toLocaleString() : 'Not yet checked';
  const stateLabel = value => ({passed: 'Checks passed', failure: 'Checks need attention', running: 'Checks running', queued: 'Checks queued', conflict: 'Merge conflict', changes_requested: 'Review changes requested', merged: 'Merged', closed: 'Closed', draft: 'Draft', active: 'Active', paused: 'Paused', stopped: 'Stopped', blocked: 'Access needs review'})[value] || value;
  let generation = 0, controller = null, timer = 0, paused = false, busy = false;
  let disposed = false, page = 1, next = null, state = null, backoff = 0;
  let monitoring = null, mutation = false;

  function stop() {
    generation++; busy = false; clearTimeout(timer); controller?.abort();
    controls();
  }
  function clearPrivate() {
    cards.replaceChildren(); events.replaceChildren(); watches.replaceChildren();
    monitoring = null; state = null; repo.replaceChildren();
    health.textContent = 'Reload your account and GitHub connection to verify monitoring.';
    watchHelp.textContent = 'Saved watch details are hidden until your current access is verified.';
  }
  function controls() {
    root.setAttribute('aria-busy', String(busy || mutation));
    for (const button of root.querySelectorAll('[data-github-watch-action]')) {
      button.disabled = mutation || button.dataset.unavailable === 'true';
    }
    repo.disabled = mutation;
    $('[data-github-refresh]').disabled = mutation;
    $('[data-github-prev]').disabled = mutation || page === 1;
    $('[data-github-next]').disabled = mutation || !next;
  }
  async function api(action, fields = {}, mutating = false) {
    const gen = generation, request = new AbortController();
    if (!mutating) controller = request;
    const timeout = setTimeout(() => request.abort(), 21000);
    try {
      const response = await fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: request.signal,
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, owner_key: cfg.owner_key, csrf_token: cfg.csrf, revision: state?.revision, ...fields})
      });
      const data = await response.json();
      if ((!mutating && gen !== generation) || disposed) throw new DOMException('View changed', 'AbortError');
      if (!response.ok || data.ok !== true || data.owner_key !== cfg.owner_key) {
        if (data.retry_after) backoff = Date.now() + Math.min(86400, Number(data.retry_after)) * 1000;
        throw Object.assign(Error(data.error || 'GitHub could not be verified.'), {clear: data.clear === true || data.owner_key !== undefined && data.owner_key !== cfg.owner_key, status: response.status});
      }
      return data;
    } finally {
      clearTimeout(timeout);
      if (controller === request) controller = null;
    }
  }
  function watchButton(text, action, fields, unavailable = false) {
    const button = node('button', text, 'button'); button.type = 'button';
    button.dataset.githubWatchAction = action; button.dataset.unavailable = String(unavailable);
    button.dataset.githubWatchOperation = fields.operation || '';
    button.disabled = mutation || unavailable;
    button.addEventListener('click', () => void mutate(action, fields));
    return button;
  }
  function renderWatches() {
    const rows = monitoring?.watches || [];
    watches.dataset.stale = 'false';
    health.textContent = monitoring?.health?.message || 'Background monitoring could not be verified.';
    health.dataset.state = monitoring?.health?.state || 'unavailable';
    if (monitoring?.health?.last_tick_epoch) {
      health.append(node('span', ' Last worker check: ' + date(monitoring.health.last_tick_epoch) + '.', 'github-health-time'));
    }
    watchHelp.textContent = !monitoring?.available
      ? 'Run Database Upgrade to enable saved watches. You can continue browsing pull requests below.'
      : !state?.connected ? 'Reconnect GitHub to resume checking. You can stop saved watches here.'
      : !state.updates ? 'Enable GitHub updates in Connections before creating or resuming a watch.'
      : 'Saved watches continue when this page is closed. Pausing page refresh does not pause your watches.';
    watches.replaceChildren(...rows.map(watch => {
      const article = node('article', undefined, 'github-watch'); article.dataset.watchId = watch.id;
      article.dataset.watchStatus = watch.status;
      if (watch.access_current) {
        const title = '#' + watch.number + ' · ' + (watch.record?.title || 'Pull request');
        article.append(link(title, watch.record?.url || 'https://github.com/' + watch.repository + '/pull/' + watch.number));
        article.append(node('p', watch.repository, 'pr-muted'));
      } else article.append(node('h3', 'Saved watch · access needs review'));
      const badge = node('span', stateLabel(watch.status), 'pr-badge'); badge.dataset.state = watch.status; article.append(badge);
      if (watch.access_current && watch.record) {
        article.append(node('p', 'Latest observation: ' + stateLabel(watch.record.state) + ' · Head ' + watch.record.head.slice(0, 12)));
      }
      article.append(node('p', 'Last successful check: ' + date(watch.last_success_epoch), 'pr-muted'));
      if (watch.status === 'active' && watch.next_due_epoch > 0) {
        article.append(node('p', 'Next scheduled check: ' + date(watch.next_due_epoch), 'pr-muted'));
      }
      if (watch.health?.message) article.append(node('p', watch.health.message, 'github-watch-health'));
      const actions = node('div', undefined, 'github-watch-actions');
      const fields = {watch_id: watch.id, watch_revision: watch.revision};
      if (watch.status === 'active') actions.append(watchButton('Pause watch', 'watch_control', {...fields, operation: 'pause'}));
      const canResume = state?.connected && state.updates && state.repositories.some(repository => repository.id === watch.repository_id);
      if (watch.status !== 'active') actions.append(watchButton('Resume watch', 'watch_control', {...fields, operation: 'resume'}, !canResume));
      if (watch.status !== 'stopped') actions.append(watchButton('Stop watch', 'watch_control', {...fields, operation: 'stop'}));
      else actions.append(watchButton('Remove saved watch', 'watch_control', {...fields, operation: 'remove'}));
      article.append(actions);
      return article;
    }));
    if (!rows.length) watches.append(node('p', monitoring?.available ? 'No saved watches yet. Choose Watch PR below to follow a pull request in the background.' : 'Saved watches are not available until the database is upgraded.', 'pr-muted'));
  }
  function markMonitoringStale() {
    health.dataset.state = 'unavailable';
    health.textContent = 'Monitoring could not be refreshed. Saved watch details may be out of date.';
    if (monitoring?.health?.last_tick_epoch) {
      health.append(node('span', 'Last observed worker check: ' + date(monitoring.health.last_tick_epoch) + '.', 'github-health-time'));
    }
    watchHelp.textContent = 'Refresh to verify current monitoring. The saved observations below are from the last successful read.';
    watches.dataset.stale = 'true';
    for (const item of watches.querySelectorAll('.github-watch-health')) {
      item.textContent = 'Saved observation. Current watch status and monitoring health could not be verified.';
    }
  }
  function render(base, record) {
    const card = node('article', undefined, 'pr-card'); card.dataset.pr = String(base.number);
    const row = record || base;
    card.append(link('#' + row.number + ' · ' + (row.title || 'Pull request'), row.url));
    if (record) {
      const badge = node('span', stateLabel(row.state), 'pr-badge'); badge.dataset.state = row.state;
      card.append(badge, node('p', 'Head ' + row.head.slice(0, 12), 'pr-muted'));
      const progress = node('progress'); progress.max = Math.max(1, row.total); progress.value = row.finished;
      progress.setAttribute('aria-label', 'Checks finished');
      card.append(progress, node('p', row.finished + '/' + row.total + ' discovered checks finished · ' + row.counts.success + ' passed · ' + row.counts.failure + ' failed'));
      const details = node('details'); details.append(node('summary', 'Checks & workflows'));
      for (const check of [...row.checks, ...row.workflows]) details.append(node('p', check.name + ' · ' + check.state));
      card.append(details);
    } else card.append(node('p', 'Reading current head…', 'pr-muted'));
    const saved = monitoring?.watches?.find(watch => watch.repository_id === Number(repo.value) && watch.number === row.number);
    if (saved) card.append(node('p', 'Saved watch: ' + saved.status + '. Manage it above.', 'github-watch-existing'));
    else card.append(watchButton('Watch PR #' + row.number, 'watch_create', {repository_id: Number(repo.value), number: row.number}, !monitoring?.available || !state?.updates));
    return card;
  }
  async function mutate(action, fields) {
    if (mutation || disposed) return;
    mutation = true; stop(); controls();
    watchMessage.hidden = false; watchMessage.textContent = 'Saving your watch…';
    try {
      await api(action, fields, true);
      if (disposed) return;
      watchMessage.textContent = action === 'watch_create' ? 'Watch saved. Background monitoring health is shown above.'
        : fields.operation === 'pause' ? 'Watch paused. No new checks will be scheduled for it.'
        : fields.operation === 'stop' ? 'Watch stopped.' : fields.operation === 'remove' ? 'Saved watch removed. GitHub and conversation history are unchanged.' : 'Watch resumed. The next server check is pending.';
    } catch (error) {
      if (disposed) return;
      if (error.clear) clearPrivate();
      watchMessage.textContent = error.name === 'AbortError' || !error.status
        ? 'The save response was interrupted. Refresh to verify the saved watch before retrying.' : error.message;
    } finally {
      mutation = false; controls();
      // Re-read owner-bound state instead of displaying a possibly outdated mutation response.
      if (!disposed && !document.hidden) await update(true);
    }
  }
  async function update(force = false) {
    if (busy || mutation || disposed || paused && !force || document.hidden) return;
    busy = true; const gen = ++generation; clearTimeout(timer);
    let monitoringRefreshed = false;
    controls();
    try {
      status.textContent = 'Reading your GitHub connection…';
      const old = repo.value, nextState = (await api('state')).state;
      if (gen !== generation) return;
      if (state && state.revision !== nextState.revision) { cards.replaceChildren(); events.replaceChildren(); watches.replaceChildren(); monitoring = null; }
      state = nextState;
      repo.replaceChildren(...state.repositories.map(repository => { const option = node('option', repository.full_name); option.value = String(repository.id); return option; }));
      if (state.repositories.some(repository => String(repository.id) === old)) repo.value = old;
      monitoring = (await api('watches')).monitoring;
      if (gen !== generation) return;
      renderWatches();
      monitoringRefreshed = true;
      if (!state.connected || !repo.value) {
        cards.replaceChildren(); events.replaceChildren(); next = null;
        status.textContent = 'Connect GitHub and choose repositories in Connections.'; return;
      }
      if (Date.now() < backoff) {
        status.textContent = 'GitHub browsing resumes after ' + new Date(backoff).toLocaleTimeString() + '. Saved watch health remains available above.'; return;
      }
      const found = await api('list', {repository_id: Number(repo.value), page});
      if (gen !== generation) return;
      next = found.next_page; cards.replaceChildren(...found.items.map(row => render(row)));
      for (const base of found.items) {
        if (gen !== generation || document.hidden) return;
        status.textContent = 'Reading PR #' + base.number + '…';
        const data = await api('pr', {repository_id: Number(repo.value), number: base.number});
        if (gen !== generation) return;
        cards.querySelector('[data-pr="' + base.number + '"]')?.replaceWith(render(base, data.record));
      }
      const feed = (await api('events')).events;
      if (gen !== generation) return;
      events.replaceChildren(...feed.map(event => {
        const article = node('article', undefined, 'github-event');
        article.append(link('#' + event.number + ' · ' + event.title, event.url), node('p', event.label + ' · ' + date(event.epoch)));
        return article;
      }));
      if (!feed.length) events.append(node('p', 'No new milestones since tracking began.'));
      status.textContent = found.items.length
        ? 'Current heads observed at ' + new Date().toLocaleTimeString() + '. ' + (paused ? 'Page refresh is paused; saved watches continue on the server.' : 'This page refreshes every 90 seconds.')
        : 'No open pull requests in this repository. Saved watches remain available above.';
    } catch (error) {
      if (gen === generation && !disposed) {
        if (error.clear) clearPrivate();
        else if (!monitoringRefreshed) markMonitoringStale();
        status.textContent = error.name === 'AbortError' ? 'This refresh timed out. Retry to verify current GitHub information.' : error.message;
      }
    } finally {
      if (gen === generation) {
        busy = false; controls(); $('[data-github-page]').textContent = 'Page ' + page;
        if (!paused && !document.hidden && !disposed) timer = setTimeout(() => void update(), 90000);
      }
    }
  }
  repo.addEventListener('change', () => { stop(); cards.replaceChildren(); page = 1; void update(true); });
  $('[data-github-refresh]').addEventListener('click', () => { stop(); void update(true); });
  $('[data-github-pause]').addEventListener('click', event => {
    paused = !paused; stop(); event.currentTarget.textContent = paused ? 'Resume page refresh' : 'Pause page refresh';
    status.textContent = paused ? 'Page refresh paused. Saved watches continue on the server.' : 'Resuming page refresh…';
    if (!paused) void update();
  });
  $('[data-github-prev]').addEventListener('click', () => { if (page > 1) { stop(); page--; void update(true); } });
  $('[data-github-next]').addEventListener('click', () => { if (next) { stop(); page = next; void update(true); } });
  document.addEventListener('visibilitychange', () => { stop(); if (!document.hidden) void update(); });
  window.addEventListener('pagehide', () => { disposed = true; stop(); });
  void update();
})();
