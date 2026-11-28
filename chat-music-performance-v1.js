/* Artist workspace reports are separate from personal listening and playback. */
(() => {
  'use strict';
  if (window.VP3MusicPerformanceV1) return;
  const cfg = window.VP3_MUSIC_PERFORMANCE_V1;
  const thread = document.getElementById('chatThread');
  const owner = Number(cfg?.ownerKey), agent = cfg?.agentId, binding = cfg?.workingAttentionBinding;
  const ownerKey = cfg?.ownerKey, csrfToken = cfg?.csrfToken, configuredEndpoint = cfg?.endpoint;
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const count = value => Number.isSafeInteger(value) && value >= 0;
  const text = (value, max) => typeof value === 'string' && value.trim().length > 0 && Array.from(value).length <= max;
  const hex = (value, size) => typeof value === 'string' && new RegExp('^[a-f0-9]{' + size + '}$').test(value);
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(value);
  const stamp = value => typeof value === 'string' && value.length <= 40
    && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/.test(value)
    && Number.isFinite(Date.parse(value));
  const copy = value => JSON.parse(JSON.stringify(value));
  if (!thread || !positive(owner) || !count(agent) || !text(binding, 500) || !text(cfg?.csrfToken, 500)) return;
  let endpoint;
  try {
    endpoint = new URL(cfg.endpoint, location.href);
    if (endpoint.origin !== location.origin || !endpoint.pathname.endsWith('/api/music-performance-v1.php')
      || endpoint.username || endpoint.password || endpoint.search || endpoint.hash) return;
  } catch (_) { return; }
  const continuity = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const protocol = 'vp3_music_performance_v1';
  const metricKeys = ['playback_requests','starts','qualified_plays','listening_ms','completed_plays',
    'completion_known_plays','completion_percent','legacy_sessions','legacy_listening_ms',
    'emitted_bytes','reserved_bytes','media_requests'];
  const sourceNames = {all:'VP3 + connected sites',native:'VP3 player',provider:'Connected artist sites',legacy:'Legacy history'};
  const trafficNames = {audience:'Audience observations',tests:'Known previews and staging',all:'All observed traffic'};
  let epoch = 0, suspended = false, lastReport = null;
  const records = new Set(), messages = new WeakMap();
  const node = (tag, content, className) => {
    const element = document.createElement(tag);
    if (content !== undefined && content !== null) element.textContent = String(content);
    if (className) element.className = className;
    return element;
  };
  function button(label, action, name) {
    const element = node('button', label);
    element.type = 'button';
    element.dataset['performance' + name[0].toUpperCase() + name.slice(1)] = '';
    element.dataset.performanceFocus = name;
    element.addEventListener('click', action);
    return element;
  }
  function allowed() {
    const live = window.STONEFELLOW_CHAT, chat = continuity(), current = window.VP3_MUSIC_PERFORMANCE_V1;
    return !suspended && current?.ownerKey === ownerKey && current.agentId === agent
      && current.csrfToken === csrfToken && current.endpoint === configuredEndpoint && current.workingAttentionBinding === binding
      && Number(live?.userId) === owner && Number(live?.agentId || 0) === agent
      && live?.workingAttentionBinding === binding && live?.csrf === csrfToken && chat?.agentId?.() === agent
      && chat?.isReady?.() === true && !chat?.isRestoring?.() && positive(chat?.conversationId?.())
      && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function current(record) {
    return records.has(record) && record.epoch === epoch && allowed()
      && continuity().conversationId() === record.cid && record.root.isConnected;
  }
  function scoped(value, cid) {
    return value?.protocol === protocol && value.owner_user_id === owner
      && value.agent_id === agent && value.conversation_id === cid;
  }
  function marker(value, cid) {
    if (!scoped(value, cid) || value.reference?.kind !== 'snapshot' || !hex(value.reference.id, 32)
      || !hex(value.result_hash, 64)) return null;
    return {protocol,owner_user_id:owner,agent_id:agent,conversation_id:cid,
      reference:{kind:'snapshot',id:value.reference.id},result_hash:value.result_hash};
  }
  const sameReference = (left, right) => left?.reference?.id === right?.reference?.id && left?.result_hash === right?.result_hash;
  function selectors(view, value) {
    if (!value || typeof value !== 'object' || Array.isArray(value) || !positive(value.workspace_id)
      || !['audience','tests','all'].includes(value.traffic)) return null;
    if (view === 'totals') {
      if (Object.keys(value).some(key => !['workspace_id','channel','traffic'].includes(key))
        || !['all','native','provider'].includes(value.channel)) return null;
      return {workspace_id:value.workspace_id,channel:value.channel,traffic:value.traffic};
    }
    if (view !== 'dated' || Object.keys(value).some(key => !['workspace_id','period','start_date','end_date','timezone',
      'channel','traffic','recording_id','album_id','site_id'].includes(key))
      || value.period !== 'custom' || !['all','native','provider','legacy'].includes(value.channel)
      || value.channel === 'legacy' && value.traffic !== 'all'
      || !/^\d{4}-\d{2}-\d{2}$/.test(value.start_date) || !/^\d{4}-\d{2}-\d{2}$/.test(value.end_date)
      || value.start_date > value.end_date || !text(value.timezone, 100)
      || value.recording_id !== '' && !uuid(value.recording_id)
      || !count(value.album_id) || value.site_id !== '' && (!uuid(value.site_id) || !['all','provider'].includes(value.channel))) return null;
    try { new Intl.DateTimeFormat('en', {timeZone:value.timezone}).format(); } catch (_) { return null; }
    for (const date of [value.start_date,value.end_date]) {
      const parsed = new Date(date + 'T00:00:00Z');
      if (!Number.isFinite(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== date) return null;
    }
    if ((Date.parse(value.end_date) - Date.parse(value.start_date)) / 86400000 >= 366) return null;
    return {workspace_id:value.workspace_id,period:'custom',start_date:value.start_date,end_date:value.end_date,
      timezone:value.timezone,channel:value.channel,traffic:value.traffic,recording_id:value.recording_id,
      album_id:value.album_id,site_id:value.site_id};
  }
  function metrics(value) {
    if (!value || !metricKeys.every(key => key === 'completion_percent'
      ? value[key] === null || typeof value[key] === 'number' && Number.isFinite(value[key]) && value[key] >= 0 && value[key] <= 100
      : count(value[key]))) return null;
    return Object.fromEntries(metricKeys.map(key => [key,value[key]]));
  }
  function reportUrl(value, view, selected) {
    let url;
    try { url = new URL(value, location.href); } catch (_) { return null; }
    if (url.origin !== location.origin || url.username || url.password
      || url.pathname !== endpoint.pathname.replace('/api/music-performance-v1.php','/music-workspace.php')
      || url.hash !== (view === 'dated' ? '#musicOverview' : '#musicListeningTotals')) return null;
    const expected = {workspace:String(selected.workspace_id),performance:view,
      mp_channel:selected.channel,mp_traffic:selected.traffic};
    if (view === 'dated') {
      Object.assign(expected, {mp_start_date:selected.start_date,mp_end_date:selected.end_date,mp_timezone:selected.timezone});
      if (selected.recording_id) expected.mp_recording_id = selected.recording_id;
      if (selected.album_id) expected.mp_album_id = String(selected.album_id);
      if (selected.site_id) expected.mp_site_id = selected.site_id;
    }
    if ([...url.searchParams].length !== Object.keys(expected).length
      || Object.entries(expected).some(([key, item]) => url.searchParams.getAll(key).length !== 1 || url.searchParams.get(key) !== item)) return null;
    return url.href;
  }
  function performance(value, cid, compact = false) {
    const ref = marker(value, cid), selected = selectors(value?.view, value?.selectors);
    const summary = metrics(value?.summary);
    if (!ref || !selected || !summary || value.workspace?.id !== selected.workspace_id || !text(value.workspace.name, 190)
      || !stamp(value.snapshot_at) || !value.availability || typeof value.availability !== 'object'
      || !['native','provider','legacy'].every(key => ['available','unavailable','not_selected'].includes(value.availability[key]))
      || !value.coverage || !Array.isArray(value.coverage.notes) || value.coverage.notes.length > 40
      || value.coverage.notes.some(note => !text(note, 1500))) return null;
    if (value.view === 'dated' && (value.period?.basis !== 'session_start_cohort_v1'
      || value.period.start_date !== selected.start_date || value.period.end_date !== selected.end_date
      || value.period.timezone !== selected.timezone)) return null;
    if (value.view === 'totals' && value.period !== null) return null;
    if (!Array.isArray(value.actions) || value.actions.length !== 2) return null;
    const open = value.actions.find(action => action?.type === 'open_report');
    const refresh = value.actions.find(action => action?.type === 'refresh');
    const href = reportUrl(open?.url, value.view, selected), refreshSelectors = selectors(value.view, refresh?.selectors);
    if (open?.label !== 'Open report' || refresh?.label !== 'Refresh' || refresh.view !== value.view
      || !href || !refreshSelectors || JSON.stringify(refreshSelectors) !== JSON.stringify(selected)) return null;
    const result = {...ref,workspace:{id:value.workspace.id,name:value.workspace.name},view:value.view,
      snapshot_at:value.snapshot_at,period:copy(value.period),selectors:selected,summary,
      coverage:copy(value.coverage),availability:copy(value.availability),href,compact};
    if (value.selection_labels !== undefined) {
      if (!value.selection_labels || typeof value.selection_labels !== 'object' || Array.isArray(value.selection_labels)
        || Object.keys(value.selection_labels).some(key => !['recording','album','site'].includes(key))
        || !['recording','album','site'].every(key => selected[key + '_id']
          ? value.selection_labels[key] === null || typeof value.selection_labels[key] === 'string' && Array.from(value.selection_labels[key]).length <= 190
          : value.selection_labels[key] === null)) return null;
      result.selection_labels = copy(value.selection_labels);
    }
    if (compact) return result;
    if (!positive(value.origin?.conversation_id) || value.origin.message_id !== null && !positive(value.origin.message_id)) return null;
    result.origin = copy(value.origin);
    if (value.view === 'totals' && (value.history?.basis !== 'all_retained_measured_history_v1'
      || value.history.complete_lifetime !== false
      || ![value.history.first_measured_at,value.history.last_measured_at].every(item => item === null || stamp(item)))) return null;
    result.history = value.view === 'totals' ? copy(value.history) : null;
    const ranking = value.ranking, page = ranking?.pagination;
    if (ranking?.metric !== (value.view === 'dated' ? 'listening_ms' : 'qualified_plays')
      || !Array.isArray(ranking.items) || ranking.items.length > 20 || !count(page?.total)
      || page.offset !== 0 || page.limit !== 20 || typeof page.has_more !== 'boolean'
      || ranking.items.length > page.total || page.has_more !== (page.total > ranking.items.length)) return null;
    const seen = new Set();
    for (const row of ranking.items) {
      if (!uuid(row?.recording_id) || !positive(row.catalog_track_id) || typeof row.title !== 'string' || row.title.length > 190
        || row.album_id !== null && !positive(row.album_id)
        || row.album_title !== null && (typeof row.album_title !== 'string' || row.album_title.length > 190)
        || !metrics(row.metrics) || seen.has(row.recording_id)) return null;
      seen.add(row.recording_id);
    }
    result.ranking = copy(ranking);
    return result;
  }
  function proof(value, ref) {
    if (!value || !sameReference(value, ref) || value.reference?.kind !== 'snapshot'
      || !hex(value.token, 64) || typeof value.generation !== 'string' || !/^[1-9]\d{0,19}$/.test(value.generation)
      || !stamp(value.expires_at) || Date.parse(value.expires_at) <= Date.now()) return null;
    return copy(value);
  }
  function clearAnswer(record, unavailable = false) {
    if (record.message) {
      const summary = record.message.querySelector('.message-text');
      if (summary) summary.textContent = unavailable
        ? 'This artist performance report is unavailable in the current private Chat.'
        : 'Artist workspace performance.';
    }
  }
  function dispose(record, retainMarker = false) {
    record.controller?.abort();
    record.operation++;
    record.pending = null; record.review = null; record.data = null;
    clearAnswer(record, true);
    record.root.remove();
    if (record.message) {
      messages.delete(record.message);
      if (retainMarker && record.marker) record.message._vp3MusicPerformanceV1 = copy(record.marker);
      else delete record.message._vp3MusicPerformanceV1;
      delete record.message._vp3MusicPerformanceReviewV1;
    }
    records.delete(record);
    if (lastReport === record) lastReport = null;
  }
  function clear(retainMarkers = false) {
    epoch++;
    for (const record of [...records]) dispose(record, retainMarkers === true && record.source === 'chat');
  }
  function stillCurrent(record, operation) {
    if (current(record) && (operation === undefined || operation === record.operation)) return true;
    if (records.has(record) && (!allowed() || continuity()?.conversationId?.() !== record.cid)) dispose(record);
    return false;
  }
  const integer = value => value.toLocaleString();
  function duration(value) {
    const seconds = Math.floor(value / 1000);
    return seconds < 60 ? seconds + ' s' : seconds < 3600 ? Math.floor(seconds / 60) + ' m ' + seconds % 60 + ' s'
      : integer(Math.floor(seconds / 3600)) + ' h ' + Math.floor(seconds % 3600 / 60) + ' m';
  }
  function displayStamp(value) {
    return new Intl.DateTimeFormat(undefined, {dateStyle:'medium',timeStyle:'short',timeZone:'UTC'}).format(new Date(value)) + ' UTC';
  }
  function metric(key, label, value, note) {
    const item = node('div', null, 'vp3-performance-metric');
    item.dataset.performanceMetric = key;
    item.append(node('dt', label), node('dd', value), node('small', note));
    return item;
  }
  function availability(data) {
    const selected = data.selectors.site_id ? ['provider']
      : data.selectors.channel === 'all' ? ['native','provider'] : [data.selectors.channel];
    return {any:selected.some(key => data.availability[key] === 'available'),
      partial:selected.some(key => data.availability[key] !== 'available')};
  }
  function render(record) {
    const active = document.activeElement;
    const focus = record.root.contains(active) ? active?.dataset?.performanceFocus : record.focus;
    const root = record.root, data = record.data;
    root.replaceChildren();
    root.setAttribute('aria-busy', record.busy ? 'true' : 'false');
    const header = node('header', null, 'vp3-performance-heading');
    header.append(node('p', record.source === 'top-of-mind' ? 'Last report' : 'Artist performance', 'vp3-performance-kicker'));
    if (data) {
      header.append(node('h3', data.workspace.name));
      header.append(node('p', data.view === 'dated'
        ? data.period.start_date + ' — ' + data.period.end_date + ' · ' + data.period.timezone
        : 'All retained measured history', 'vp3-performance-period'));
      header.append(node('p', sourceNames[data.selectors.channel] + ' · ' + trafficNames[data.selectors.traffic], 'vp3-performance-meta'));
      const selected = node('dl', null, 'vp3-performance-filters');
      selected.dataset.performanceFilters = '';
      const song = data.ranking?.items.find(item => item.recording_id === data.selectors.recording_id);
      const album = data.ranking?.items.find(item => item.album_id === data.selectors.album_id);
      for (const [key, label, fallback] of [
        ['recording','Song',song?.title || 'One selected song'],
        ['album','Album',album?.album_title || 'One selected album'],
        ['site','Artist site','One selected artist site']
      ]) if (data.selectors[key + '_id']) {
        const row = node('div');
        row.append(node('dt', label), node('dd', data.selection_labels?.[key] || fallback)); selected.append(row);
      }
      if (selected.children.length) header.append(selected);
      const time = node('time', 'Snapshot: ' + displayStamp(data.snapshot_at), 'vp3-performance-meta');
      time.dateTime = data.snapshot_at; header.append(time);
    }
    root.append(header);
    const status = node('p', record.status || '', 'vp3-performance-status');
    status.dataset.performanceStatus = ''; status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
    if (!record.status) status.hidden = true;
    root.append(status);
    if (data) {
      const available = availability(data), summary = data.summary, legacy = data.selectors.channel === 'legacy';
      const grid = node('dl', null, 'vp3-performance-metrics');
      const label = available.partial ? 'Available sources only' : 'Accepted observations';
      if (legacy) grid.append(
        metric('legacy_sessions', 'Legacy sessions', available.any ? integer(summary.legacy_sessions) : 'Unavailable', 'Separate historical evidence'),
        metric('legacy_listening_ms', 'Legacy listening', available.any ? duration(summary.legacy_listening_ms) : 'Unavailable', 'Not measured qualified plays'));
      else {
        grid.append(metric('qualified_plays', 'Qualified plays', available.any ? integer(summary.qualified_plays) : 'Unavailable', 'At least 10 seconds accepted'),
          metric('listening_ms', 'Accepted listening', available.any ? duration(summary.listening_ms) : 'Unavailable', label));
        if (record.source !== 'top-of-mind') {
          grid.append(metric('starts', 'Playback starts', available.any ? integer(summary.starts) : 'Unavailable', 'Acknowledged playback'));
          if (data.view === 'dated') grid.append(metric('completion_percent', 'Completion', available.any && summary.completion_percent !== null
            ? summary.completion_percent.toLocaleString(undefined, {maximumFractionDigits:1}) + '%' : 'Unavailable',
          integer(summary.completed_plays) + ' of ' + integer(summary.completion_known_plays) + ' starts with known duration'));
        }
      }
      root.append(grid);
      if (!available.any) root.append(node('p', 'The selected measurement sources are unavailable. No measured count is being reported.', 'vp3-performance-note'));
      else if (available.partial) root.append(node('p', 'Partial coverage: these figures include available measurement sources only.', 'vp3-performance-note'));
      else if (!summary.playback_requests && !legacy) root.append(node('p', 'No matching measured listening is recorded for this scope.', 'vp3-performance-note'));
      if (record.source !== 'top-of-mind' && data.ranking) {
        const ranking = node('section', null, 'vp3-performance-ranking'); ranking.dataset.performanceRanking = '';
        ranking.append(node('h4', legacy ? 'Songs in this legacy report'
          : data.ranking.metric === 'listening_ms' ? 'Songs by accepted listening' : 'Songs by qualified plays'));
        const list = node('ol');
        const items = record.expanded ? data.ranking.items : data.ranking.items.slice(0, 3);
        for (const row of items) {
          const item = node('li'), name = node('div', null, 'vp3-performance-song');
          name.append(node('strong', row.title || 'Untitled song'));
          if (row.album_title) name.append(node('small', row.album_title));
          item.append(name, node('span', !available.any ? 'Measurement unavailable' : legacy
            ? integer(row.metrics.legacy_sessions) + ' legacy sessions · ' + duration(row.metrics.legacy_listening_ms)
            : integer(row.metrics.qualified_plays) + ' qualified plays · ' + duration(row.metrics.listening_ms)));
          list.append(item);
        }
        if (items.length) ranking.append(list);
        else ranking.append(node('p', 'No safely associated songs are available for this report.'));
        if (data.ranking.items.length > 3) {
          const more = button(record.expanded ? 'Show fewer' : 'Show all ' + data.ranking.items.length, () => {
            if (!current(record)) return;
            record.expanded = !record.expanded; render(record);
          }, 'more');
          more.setAttribute('aria-expanded', record.expanded ? 'true' : 'false'); ranking.append(more);
        }
        if (data.ranking.pagination.has_more) ranking.append(node('p',
          'Showing the first ' + data.ranking.items.length + ' of ' + integer(data.ranking.pagination.total) + ' songs. Open report to explore the full list.',
          'vp3-performance-meta'));
        root.append(ranking);
      }
      const details = node('details', null, 'vp3-performance-coverage');
      details.dataset.performanceCoverage = ''; details.open = record.coverageOpen;
      details.addEventListener('toggle', () => { record.coverageOpen = details.open; });
      details.append(node('summary', 'Coverage and counting details'));
      details.append(node('p', data.view === 'dated'
        ? 'Dates select sessions begun in this period. Figures include their cumulative accepted listening at the snapshot time, rather than time allocated to calendar days.'
        : 'These figures cover retained measured history. They do not establish a complete lifetime total.'));
      details.append(node('p', 'Play sessions are not unique people. Active sessions can change as later events are accepted. Artist workspace totals are separate from your personal listening history.'));
      if (data.view === 'dated') details.append(node('p', 'Completion requires at least 80% of a known duration. Its percentage uses only starts with known duration.'));
      for (const note of data.coverage.notes) details.append(node('p', note));
      if (data.summary.legacy_sessions || data.summary.legacy_listening_ms) details.append(node('p',
        'Separate legacy evidence: ' + integer(data.summary.legacy_sessions) + ' sessions · ' + duration(data.summary.legacy_listening_ms) + '.'));
      root.append(details);
      const actions = node('div', null, 'vp3-performance-actions');
      const refresh = button('Refresh', () => refreshReport(record), 'refresh');
      refresh.disabled = record.busy;
      const open = node('a', 'Open report');
      open.href = data.href; open.dataset.performanceOpenReport = ''; open.dataset.performanceFocus = 'open-report';
      actions.append(refresh, open); root.append(actions);
      if (data.origin?.conversation_id && data.origin.conversation_id !== record.cid) root.append(node('p',
        'This report was first requested in another private Chat for this Agent.', 'vp3-performance-meta'));
    }
    if (record.pending && !record.busy && record.retryable) {
      root.append(button('Retry', () => void sendPending(record), 'retry'));
    }
    if (focus && !record.busy) {
      const target = [...root.querySelectorAll('[data-performance-focus]')].find(item => item.dataset.performanceFocus === focus);
      target?.focus({preventScroll:true}); record.focus = '';
    }
  }
  function createRecord(container, cid, source, message = null) {
    const root = node('section', null, 'vp3-music-performance');
    root.dataset.musicPerformance = ''; root.dataset.performanceSource = source;
    root.setAttribute('aria-label', source === 'top-of-mind' ? 'Last artist performance report' : 'Artist performance report');
    container.append(root);
    const record = {root,message,cid,source,epoch,operation:0,controller:null,pending:null,review:null,
      data:null,busy:false,retryable:false,status:'',expanded:false,coverageOpen:false,focus:'',hold:null,reviewedGeneration:null};
    records.add(record);
    return record;
  }
  function requestBody(record, fields) {
    return {protocol,csrf_token:csrfToken,agent_id:agent,conversation_id:record.cid,...fields};
  }
  function begin(record, fields) {
    if (!current(record)) return;
    record.controller?.abort(); record.operation++;
    record.pending = requestBody(record, fields); record.retryable = false;
    void sendPending(record);
  }
  function refreshReport(record) {
    if (!current(record) || record.busy || !record.data) return;
    const requestId = globalThis.crypto?.randomUUID?.();
    if (!uuid(requestId)) { record.status = 'A secure request could not be created. Reload this page and try again.'; render(record); return; }
    const data = record.data;
    record.review = null; record.focus = 'refresh'; record.expanded = false;
    begin(record, {action:'report',request_id:requestId,view:data.view,selectors:copy(data.selectors)});
  }
  async function sendPending(record) {
    if (!current(record) || record.busy || !record.pending) return;
    const payload = record.pending, operation = ++record.operation, controller = new AbortController();
    record.controller = controller; record.busy = true; record.retryable = false;
    record.status = payload.action === 'review' ? 'Saving this report in Last report…'
      : payload.action === 'report' ? 'Refreshing this exact report scope…' : 'Opening the saved report…';
    render(record);
    const timeout = setTimeout(() => controller.abort(), 30000);
    let response, nextReview = null;
    try {
      response = await fetch(endpoint, {method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
        headers:{'Content-Type':'application/json','Accept':'application/json','X-VP3-Working-Attention':binding},
        body:JSON.stringify(payload)});
      const data = await response.json();
      if (!stillCurrent(record, operation)) return;
      if (controller.signal.aborted) throw new Error('request_expired');
      if (!response.ok || data?.ok !== true) throw Object.assign(new Error('report_failed'), {status:response.status});
      if (payload.action === 'review') {
        if (!sameReference(data, payload) || data.reference?.kind !== 'snapshot'
          || data.generation !== payload.review_generation || !stamp(data.reviewed_at) || typeof data.replayed !== 'boolean')
          throw new Error('invalid_review');
        record.pending = null; record.review = null; record.reviewedGeneration = data.generation; record.status = '';
        window.dispatchEvent(new CustomEvent('vp3:music-performance-reviewed', {detail:{
          owner_user_id:owner,agent_id:agent,conversation_id:record.cid,reference:copy(data.reference),result_hash:data.result_hash}}));
      } else {
        const result = performance(data.performance, record.cid);
        if (!result || payload.action === 'read' && !sameReference(result, payload)
          || payload.action === 'report' && (result.view !== payload.view || JSON.stringify(result.selectors) !== JSON.stringify(payload.selectors)))
          throw new Error('invalid_report');
        record.data = result; record.marker = marker(result, record.cid); record.pending = null; record.status = '';
        clearAnswer(record);
        if (payload.action === 'report') record.review = proof(data.music_performance_review_v1, result);
        nextReview = proof(record.review, result);
        if (record.source === 'top-of-mind' && payload.action === 'report') record.hold = copy(record.marker);
      }
    } catch (error) {
      if (!stillCurrent(record, operation)) return;
      const status = error?.status || response?.status;
      const denied = [401,403,404,419].includes(status);
      record.retryable = !denied && (!status || status >= 500 || status === 429 || response?.ok);
      if (payload.action !== 'review' || denied) { record.data = null; clearAnswer(record, true); }
      if (denied) {
        record.pending = null; record.review = null; record.hold = null;
        record.status = 'This report is no longer available in your current private Chat. Check your workspace access before requesting another report.';
      } else if (payload.action === 'review') {
        record.status = record.retryable
          ? 'The report is open, but saving its place in Last report could not be confirmed. Retry to check the same acknowledgment.'
          : 'The report is open. Refresh when you want to update Last report.';
        if (!record.retryable) { record.pending = null; record.review = null; record.hold = null; }
      } else record.status = status === 409 || status === 422
        ? 'The report scope could not be verified. Request the report again with its current workspace and filters.'
        : 'The report could not be verified. Retry to check the same request.';
    } finally {
      clearTimeout(timeout);
      if (record.controller === controller) record.controller = null;
      if (stillCurrent(record, operation)) {
        record.busy = false; render(record);
        if (nextReview && record.data && !record.pending) {
          record.review = nextReview;
          begin(record, {action:'review',reference:copy(nextReview.reference),result_hash:nextReview.result_hash,
            review_token:nextReview.token,review_generation:nextReview.generation});
        }
      }
    }
  }
  function attachMessage(element, value, options = {}) {
    if (!element?.isConnected || !allowed()) return false;
    const cid = continuity().conversationId(), ref = marker(value, cid), previous = messages.get(element);
    if (!ref) {
      if (previous) dispose(previous);
      const summary = element.querySelector('.message-text');
      if (summary) summary.textContent = 'This artist performance report could not be verified for the current private Chat.';
      return false;
    }
    const liveProof = options.live === true ? proof(options.review, ref) : null;
    if (previous && current(previous) && sameReference(previous.marker, ref)) {
      if (liveProof && liveProof.generation !== previous.reviewedGeneration && previous.data && !previous.busy && !previous.pending) {
        previous.review = liveProof;
        begin(previous, {action:'review',reference:copy(liveProof.reference),result_hash:liveProof.result_hash,
          review_token:liveProof.token,review_generation:liveProof.generation});
      }
      return true;
    }
    if (previous) dispose(previous);
    const record = createRecord(element.querySelector('.message-body') || element, cid, 'chat', element);
    record.marker = ref; record.review = liveProof;
    messages.set(element, record); clearAnswer(record);
    delete element._vp3MusicPerformanceReviewV1;
    begin(record, {action:'read',reference:copy(ref.reference),result_hash:ref.result_hash});
    return true;
  }
  function attachLastReport(host, value, options = {}) {
    if (!host?.isConnected || !allowed()) { if (lastReport) dispose(lastReport); return false; }
    const cid = continuity().conversationId(), data = performance(value, cid, true);
    if (!data) { if (lastReport) dispose(lastReport); host.replaceChildren(); return false; }
    if (lastReport && (lastReport.cid !== cid || lastReport.epoch !== epoch)) dispose(lastReport);
    if (!lastReport) lastReport = createRecord(host, cid, 'top-of-mind');
    else host.replaceChildren(lastReport.root);
    const record = lastReport;
    if (record.busy || record.pending || record.hold && !sameReference(record.hold, data)
      && !sameReference(record.hold, options.afterReview)) return true;
    if (record.hold && (sameReference(record.hold, data) || sameReference(record.hold, options.afterReview))) record.hold = null;
    if (!sameReference(record.data, data)) {
      record.data = data; record.marker = marker(data, cid); record.status = '';
      record.expanded = false; record.coverageOpen = false; render(record);
    }
    return true;
  }
  function clearLastReport() { if (lastReport) dispose(lastReport); }
  function scan() {
    if (!allowed()) return;
    for (const element of thread.querySelectorAll('.message.assistant')) {
      if (element._vp3MusicPerformanceV1) attachMessage(element, element._vp3MusicPerformanceV1,
        {live:!!element._vp3MusicPerformanceReviewV1,review:element._vp3MusicPerformanceReviewV1});
    }
  }
  window.VP3MusicPerformanceV1 = Object.freeze({attachMessage,attachLastReport,clearLastReport,clear});
  window.addEventListener('stonefellow:chat-context-changing', () => { suspended = true; clear(); });
  window.addEventListener('vp3:chat-context-ready', () => { suspended = false; scan(); });
  window.addEventListener('vp3:participant-selection-changed', () => { clear(); suspended = !!window.VP3ParticipantContinuity?.selectedContext?.(); });
  window.addEventListener('pagehide', () => { suspended = true; clear(true); });
  window.addEventListener('pageshow', () => { suspended = false; scan(); });
  scan();
  window.dispatchEvent(new CustomEvent('vp3:music-performance-ready'));
})();
