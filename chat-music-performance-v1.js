/* Exact, private Music Workspace snapshots. Reading never refreshes a report. */
(() => {
  'use strict';
  if (window.VP3_MUSIC_PERFORMANCE_V1) return;
  const config = window.VP3_MUSIC_PERFORMANCE_V1_CONFIG || {};
  const protocol = 'vp3_music_performance_v1';
  const records = new Set(), attached = new WeakMap(), workspaceAccess = new Map();
  let authorityVersion = 0;
  const accessChangedMessage = 'Workspace access changed. Reopen this report after confirming your access.';
  const id = value => typeof value === 'string' && /^[a-f0-9]{32}$/.test(value);
  const hash = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(value);
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const count = value => Number.isSafeInteger(value) && value >= 0;
  const text = (value, max = 600) => typeof value === 'string' ? value.slice(0, max) : '';
  const copy = value => JSON.parse(JSON.stringify(value));
  const runtime = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const conversationId = () => Number(runtime()?.conversationId?.() ?? window.STONEFELLOW_CHAT?.initialConversationId ?? 0);
  const node = (tag, content = '', className = '') => {
    const element = document.createElement(tag);
    if (content !== '') element.textContent = String(content);
    if (className) element.className = className;
    return element;
  };
  const button = (label, action) => {
    const element = node('button', label);
    element.type = 'button'; element.addEventListener('click', action); return element;
  };
  function identityCurrent() {
    const live = window.STONEFELLOW_CHAT || {};
    return positive(Number(config.userId)) && Number(live.userId) === Number(config.userId)
      && Number.isSafeInteger(config.agentId) && config.agentId >= 0 && Number(live.agentId || 0) === config.agentId
      && typeof config.csrf === 'string' && config.csrf !== '' && live.csrf === config.csrf
      && typeof config.workingAttentionBinding === 'string' && config.workingAttentionBinding !== ''
      && live.workingAttentionBinding === config.workingAttentionBinding
      && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function scope(value) {
    return identityCurrent() && value?.owner_user_id === Number(config.userId) && value.agent_id === config.agentId
      && positive(value.conversation_id) && value.conversation_id === conversationId();
  }
  function marker(value) {
    return value?.protocol === protocol && scope(value) && value.reference?.kind === 'snapshot'
      && id(value.reference.id) && hash(value.result_hash)
      ? {protocol,owner_user_id:value.owner_user_id,agent_id:value.agent_id,conversation_id:value.conversation_id,
        reference:{kind:'snapshot',id:value.reference.id},result_hash:value.result_hash} : null;
  }
  function workspaceKey(value, workspaceId) {
    return positive(value?.owner_user_id) && Number.isSafeInteger(value.agent_id) && value.agent_id >= 0 && positive(workspaceId)
      ? [value.owner_user_id,value.agent_id,workspaceId].join(':') : null;
  }
  function workspaceAvailable(value, startedGeneration = authorityVersion) {
    const exact = marker(value), key = exact && workspaceKey(exact,value.workspace?.id);
    if (!key || !count(startedGeneration)) return false;
    const access = workspaceAccess.get(key);
    return !access || !access.blocked && access.generation <= startedGeneration;
  }
  function current(record, action = false) {
    return records.has(record) && attached.get(record.message) === record && record.card.isConnected
      && scope(record.marker) && (!action || !document.hidden && runtime()?.isReady?.() !== false && !runtime()?.isRestoring?.());
  }
  function localUrl(value, ending) {
    try {
      const url = new URL(value, location.href);
      return typeof value === 'string' && !value.includes('\\') && url.origin === location.origin
        && !url.username && !url.password && url.pathname.endsWith(ending) ? url : null;
    } catch (_) { return null; }
  }
  function reportLink(action) {
    if (action?.type !== 'open_report') return null;
    const url = localUrl(action.url, '/music-workspace.php');
    if (!url) return null;
    const link = node('a', text(action.label,100) || 'Open report');
    link.href = url.href; return link;
  }
  const number = value => count(value) ? value.toLocaleString() : 'Unavailable';
  const percent = value => value === null ? 'Unknown' : typeof value === 'number' && Number.isFinite(value)
    && value >= 0 && value <= 100 ? value.toLocaleString(undefined,{maximumFractionDigits:1}) + '%' : 'Unavailable';
  const signed = (value, suffix = '') => typeof value === 'number' && Number.isFinite(value)
    ? (value > 0 ? '+' : '') + value.toLocaleString(undefined,{maximumFractionDigits:1}) + suffix : 'Not comparable';
  const duration = value => {
    if (!count(value)) return 'Unavailable';
    const seconds = Math.floor(value / 1000);
    return seconds < 60 ? seconds + ' s' : seconds < 3600 ? Math.floor(seconds/60) + ' m ' + seconds%60 + ' s'
      : Math.floor(seconds/3600).toLocaleString() + ' h ' + Math.floor(seconds%3600/60) + ' m';
  };
  function stamp(value, zone = 'UTC') {
    const date = new Date(value);
    if (!Number.isFinite(date.getTime())) return 'Time unavailable';
    try { return new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:zone}).format(date) + ' · ' + zone; }
    catch (_) { return date.toISOString(); }
  }
  const metricKeys = ['playback_requests','starts','qualified_plays','listening_ms','completed_plays','completion_known_plays',
    'legacy_sessions','legacy_listening_ms','emitted_bytes','reserved_bytes','media_requests'];
  function metrics(value) {
    return value && metricKeys.every(key => count(value[key]))
      && (value.completion_percent === null || typeof value.completion_percent === 'number'
        && Number.isFinite(value.completion_percent) && value.completion_percent >= 0 && value.completion_percent <= 100);
  }
  function selectionLabels(value) {
    if (value === undefined || value === null) return true;
    const limits = {recording:190,album:190,site:120};
    return typeof value === 'object' && !Array.isArray(value) && Object.entries(value).every(([key,label]) =>
      Object.prototype.hasOwnProperty.call(limits,key) && (label === null || typeof label === 'string'
        && Array.from(label).length <= limits[key] && !/[\u0000-\u001f\u007f]/.test(label)));
  }
  function validReport(value, expected) {
    const ref = marker(value);
    if (!ref || ref.reference.id !== expected.reference.id || ref.result_hash !== expected.result_hash
      || !positive(value.workspace?.id) || !text(value.workspace.name,190) || !['dated','totals'].includes(value.view)
      || !metrics(value.summary) || !value.coverage || !value.availability || !value.selectors
      || value.selectors.workspace_id !== value.workspace.id || !Number.isFinite(Date.parse(value.snapshot_at))
      || !Array.isArray(value.ranking?.items) || value.ranking.items.length > 20
      || !value.ranking.items.every(item => metrics(item?.metrics) && typeof item.title === 'string')
      || !['listening_ms','qualified_plays'].includes(value.ranking.metric)
      || !Array.isArray(value.actions) || value.actions.length > 4 || !selectionLabels(value.selection_labels)) return false;
    if (value.view === 'dated' && (!value.period || typeof value.period.start_date !== 'string'
      || typeof value.period.end_date !== 'string' || typeof value.period.timezone !== 'string')) return false;
    if (value.comparison && (value.view !== 'dated' || value.comparison.basis !== 'preceding_equal_calendar_days_v1'
      || !['available','limited'].includes(value.comparison.status) || !metrics(value.comparison.summary)
      || !value.comparison.period || !value.comparison.deltas)) return false;
    if (value.source_activity && (value.view !== 'dated' || !['pages','surfaces'].every(key =>
      Array.isArray(value.source_activity[key]?.items) && value.source_activity[key].items.length <= 20
        && value.source_activity[key].items.every(item => metrics(item?.metrics))))) return false;
    return true;
  }
  async function request(record, fields, signal) {
    if (!current(record)) throw Object.assign(new Error('This report belongs to another private Chat.'),{status:403});
    const endpoint = localUrl(config.endpoint, '/api/music-performance-v1.php');
    if (!endpoint || endpoint.search || endpoint.hash) throw new Error('Music reports are unavailable.');
    const response = await fetch(endpoint, {method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal,
      headers:{'Content-Type':'application/json','Accept':'application/json','X-VP3-Working-Attention':config.workingAttentionBinding},
      body:JSON.stringify({protocol,csrf_token:config.csrf,agent_id:config.agentId,conversation_id:record.marker.conversation_id,...fields})});
    let data;
    try { data = await response.json(); } catch (_) { throw new Error('The music report could not be confirmed.'); }
    if (!current(record)) throw Object.assign(new Error('The account or Chat changed.'),{status:403});
    if (!response.ok || data?.ok !== true) throw Object.assign(new Error(
      [401,403,404,410].includes(response.status) ? 'This report is no longer available in your current private Chat.'
        : response.status === 419 ? 'Your session changed. Reload before opening the report.'
        : response.status === 409 ? 'The report request changed. Reopen the saved report before continuing.'
        : text(data.message || data.error) || 'The music report could not be confirmed.'),{status:response.status});
    return data;
  }
  function table(headers, rows, cells, caption) {
    const result = node('table'); result.append(node('caption',caption));
    const head = node('thead'), heading = node('tr');
    for (const label of headers) { const cell = node('th',label); cell.scope = 'col'; heading.append(cell); }
    head.append(heading); result.append(head); const body = node('tbody');
    for (const item of rows) {
      const row = node('tr'); cells(item).forEach((value,index) => {
        const cell = node('td'); cell.dataset.label = headers[index];
        cell.append(value instanceof Node ? value : document.createTextNode(String(value))); row.append(cell);
      }); body.append(row);
    }
    result.append(body); return result;
  }
  function disclosures(container, values) {
    for (const value of Array.isArray(values) ? values.slice(0,16) : []) if (typeof value === 'string' && value) {
      container.append(node('p',text(value,1200),'vp3-performance-muted'));
    }
  }
  function render(record, report) {
    if (!current(record)) return;
    record.report = report; record.card.replaceChildren(); record.card.dataset.performanceState = 'ready';
    record.card.removeAttribute('aria-busy');
    const heading = node('header','','vp3-performance-heading');
    const intro = node('div'); intro.append(node('p','MUSIC WORKSPACE','vp3-performance-kicker'),node('h3',report.workspace.name));
    const period = report.view === 'totals' ? 'All retained listening' : report.period.start_date + ' — ' + report.period.end_date + ' · ' + report.period.timezone;
    intro.append(node('p',period),node('p','Snapshot: ' + stamp(report.snapshot_at,report.period?.timezone || 'UTC'),'vp3-performance-muted'));
    heading.append(intro); record.card.append(heading);
    if (report.view === 'dated') {
      const filters = node('dl','','vp3-performance-selection'); filters.setAttribute('aria-label','Report filters');
      for (const [key,label,active] of [['recording','Recording',Boolean(report.selectors.recording_id)],
        ['album','Album',positive(report.selectors.album_id)],['site','Site',Boolean(report.selectors.site_id)]]) {
        if (!active) continue;
        const value = report.selection_labels?.[key];
        const row = node('div'); row.dataset.performanceSelection = key;
        row.append(node('dt',label),node('dd',typeof value === 'string' && value.trim() ? value : 'Name unavailable in this snapshot'));
        filters.append(row);
      }
      if (filters.children.length) record.card.append(filters);
    }
    const selected = report.selectors.site_id ? ['provider'] : report.selectors.channel === 'all' ? ['native','provider'] : [report.selectors.channel];
    const measured = selected.some(key => ['native','provider'].includes(key) && report.availability[key] === 'available');
    const metricGrid = node('div','','vp3-performance-metrics');
    const summary = report.summary;
    for (const [label,value,note] of [
      ['Qualified listens',measured ? number(summary.qualified_plays) : 'Unavailable','At least 10 seconds accepted'],
      ['Listening time',measured ? duration(summary.listening_ms) : 'Unavailable','Accepted listening in selected sessions'],
      ['Completion',measured ? percent(summary.completion_percent) : 'Unavailable',measured ? number(summary.completed_plays) + ' of ' + number(summary.completion_known_plays) + ' starts with known duration' : 'No selected measurement source is available'],
      ['Playback starts',measured ? number(summary.starts) : 'Unavailable',measured ? number(summary.playback_requests) + ' playback requests' : 'Legacy sessions are counted separately']]) {
      const item = node('article'); item.append(node('span',label),node('strong',value),node('small',note)); metricGrid.append(item);
    }
    record.card.append(metricGrid);
    if (report.comparison) {
      const previous = report.comparison, delta = previous.deltas;
      const previousMeasured = selected.some(key => ['native','provider'].includes(key) && previous.availability?.[key] === 'available');
      const section = node('section'); section.append(node('h4','Compared with the preceding period'));
      section.append(node('p',previous.period.start_date + ' — ' + previous.period.end_date + ' · ' + previous.period.timezone,'vp3-performance-muted'));
      const change = (item,key) => {
        if (!measured || !previousMeasured) return 'Not comparable';
        const entry = delta[key];
        if (key === 'completion_percent') return entry?.percentage_points === null ? 'Unknown' : signed(entry?.percentage_points,' percentage points');
        const amount = key === 'listening_ms' ? Number.isSafeInteger(entry?.absolute)
          ? (entry.absolute < 0 ? '−' : entry.absolute > 0 ? '+' : '') + duration(Math.abs(entry.absolute)) : 'Not comparable'
          : signed(entry?.absolute);
        return amount + (entry?.relative_percent === null ? ' · no percentage baseline' : ' (' + signed(entry?.relative_percent,'%') + ')');
      };
      section.append(table(['Measure','Current','Previous','Change'],['qualified_plays','listening_ms','completion_percent'], key => [
        {qualified_plays:'Qualified listens',listening_ms:'Listening time',completion_percent:'Completion'}[key],
        !measured ? 'Unavailable' : key === 'listening_ms' ? duration(summary[key]) : key === 'completion_percent' ? percent(summary[key]) : number(summary[key]),
        !previousMeasured ? 'Unavailable' : key === 'listening_ms' ? duration(previous.summary[key]) : key === 'completion_percent' ? percent(previous.summary[key]) : number(previous.summary[key]),
        change(null,key)],'Sessions created during each period, using the same filters. The figures do not explain why listening changed.'));
      if (previous.status === 'limited') section.append(node('p','This comparison has incomplete or provisional observations.','vp3-performance-notice'));
      disclosures(section,previous.notes); record.card.append(section);
    }
    const observations = Array.isArray(report.observations) ? report.observations.slice(0,8) : [];
    if (observations.length) {
      const section = node('section'); section.append(node('h4','What the report shows')); const list = node('ul');
      for (const item of observations) if (text(item?.text)) list.append(node('li',text(item.text,1200)));
      section.append(list); record.card.append(section);
    }
    if (report.recommendation?.text) {
      const section = node('section','','vp3-performance-next'); section.append(node('h4','Suggested next step'),node('p',text(report.recommendation.text,1200)));
      const link = reportLink(report.recommendation.action); if (link) section.append(link); record.card.append(section);
    }
    const songs = node('details'); songs.append(node('summary','Songs in this report (' + report.ranking.items.length + ')'));
    if (report.ranking.items.length) songs.append(table(['Song','Listens','Listening','Completion'],report.ranking.items, item => [
      text(item.title,300),measured ? number(item.metrics.qualified_plays) : 'Unavailable',measured ? duration(item.metrics.listening_ms) : 'Unavailable',
      measured ? percent(item.metrics.completion_percent) : 'Unavailable'],!measured ? 'Measured ranking is unavailable for these sources; legacy figures are counted separately.'
      : report.ranking.metric === 'listening_ms' ? 'Ranked by accepted listening time.' : 'Ranked by qualified listens.'));
    else songs.append(node('p','No matching songs are available in this snapshot.'));
    if (report.ranking.pagination?.has_more) songs.append(node('p','This snapshot includes the first 20 songs. Open the full report to view the remaining songs.','vp3-performance-muted'));
    record.card.append(songs);
    if (report.source_activity) {
      const pages = report.source_activity.pages;
      const section = node('details'); section.append(node('summary','Source-page activity (' + pages.items.length + ')'));
      if (pages.items.length) section.append(table(['Reported page','Listens','Listening'],pages.items, item => {
        const label = node('div');
        if (typeof item.url === 'string') {
          let url; try { url = new URL(item.url); } catch (_) {}
          if (url && ['http:','https:'].includes(url.protocol) && !url.username && !url.password) {
            const link = node('a',text(item.url,1000)); link.href = url.href; link.target = '_blank'; link.rel = 'noopener noreferrer'; label.append(link);
          } else label.append(node('span','Page unavailable'));
        } else label.append(node('span','Page not recorded'));
        label.append(node('small',item.provenance === 'registered_site_reported_page' ? 'Registered site · reported page' : 'Reported source context'));
        return [label,measured ? number(item.metrics.qualified_plays) : 'Unavailable',measured ? duration(item.metrics.listening_ms) : 'Unavailable'];
      },'Reported playback pages do not establish who listened or why listening changed.'));
      else section.append(node('p','No source pages were available for these filters.'));
      if (pages.pagination?.has_more) section.append(node('p','Open the full Playback page breakdown for more pages.','vp3-performance-muted'));
      const surfaces = report.source_activity.surfaces.items;
      if (surfaces.length) {
        section.append(node('h4','Player surfaces'),table(['Surface','Listens','Listening'],surfaces,item => [
          text(item.surface,100).replaceAll('_',' ') || 'Unknown',measured ? number(item.metrics.qualified_plays) : 'Unavailable',
          measured ? duration(item.metrics.listening_ms) : 'Unavailable'],'Current recorded playback surfaces.'));
      }
      record.card.append(section);
    }
    const coverage = node('details'); coverage.append(node('summary','Coverage and counting details'));
    for (const [key,label] of [['native','VP3 player'],['provider','Connected artist sites'],['legacy','Legacy history']]) {
      const included = key === 'legacy' ? !report.selectors.site_id && ['all','legacy'].includes(report.selectors.channel) && report.selectors.traffic === 'all' : selected.includes(key);
      const availability = included ? report.availability[key] : 'not_selected';
      coverage.append(node('p',label + ': ' + ({available:'Available',unavailable:'Unavailable',not_selected:'Not selected'}[availability] || 'Unavailable')));
    }
    disclosures(coverage,report.coverage.notes);
    if (summary.legacy_sessions) coverage.append(node('p',number(summary.legacy_sessions) + ' legacy sessions · ' + duration(summary.legacy_listening_ms) + ' historical listening; counted separately.'));
    coverage.append(node('p','A completed play requires at least 80% of a known duration in accepted listening. Unknown completion is not zero. Play sessions are not unique people, proof of attention or earnings.'));
    if (report.view === 'totals') coverage.append(node('p','All retained history is not a verified lifetime start date. Source-page comparisons require a dated report.'));
    record.card.append(coverage);
    const actions = node('div','','vp3-performance-actions');
    const open = report.actions.find(action => action.type === 'open_report'), link = reportLink(open);
    if (link) actions.append(link);
    const refresh = report.actions.find(action => action.type === 'refresh');
    if (refresh && ['dated','totals'].includes(refresh.view) && refresh.selectors?.workspace_id === report.workspace.id) {
      const control = button('Refresh report',() => void refreshReport(record)); control.dataset.performanceRefresh = ''; actions.append(control);
    }
    if (record.temporary) actions.append(button('Close report',() => dispose(record)));
    record.card.append(actions);
    record.status = node('p','','vp3-performance-status'); record.status.setAttribute('role','status'); record.status.setAttribute('aria-live','polite'); record.card.append(record.status);
    if (record.pending && !record.busy) showRefreshRetry(record);
    else if (record.reviewed) record.status.textContent = 'Available as Last report in Top of Mind.';
    else if (record.reviewAttempted && !record.reviewing) showReviewRetry(record);
    observeReview(record);
  }
  function validProof(proof, expected) {
    return proof?.reference?.kind === 'snapshot' && proof.reference.id === expected.reference.id && proof.result_hash === expected.result_hash
      && typeof proof.token === 'string' && proof.token.length >= 16 && proof.token.length <= 1024
      && typeof proof.generation === 'string' && proof.generation.length > 0 && proof.generation.length <= 100
      && Number.isFinite(Date.parse(proof.expires_at)) && Date.parse(proof.expires_at) > Date.now();
  }
  function observeReview(record) {
    record.observer?.disconnect();
    if (!record.live || !validProof(record.proof,record.marker) || record.reviewed) return;
    const check = () => {
      const box = record.card.getBoundingClientRect();
      if (current(record,true) && record.report && box.width > 0 && box.height > 0 && box.bottom > 0 && box.top < innerHeight
        && getComputedStyle(record.card).visibility !== 'hidden' && !record.card.closest('[hidden]')) void review(record);
    };
    if (typeof IntersectionObserver === 'function') {
      record.observer = new IntersectionObserver(entries => {if(entries.some(entry => entry.isIntersecting)) check();});
      record.observer.observe(record.card);
    }
    check();
  }
  function showReviewRetry(record) {
    record.status.replaceChildren(document.createTextNode('The report is open. Its Top of Mind update was not confirmed. '));
    if (validProof(record.proof,record.marker)) record.status.append(
      button('Retry update',() => {record.reviewAttempted = false; void review(record);}));
    else record.status.append(document.createTextNode('Refresh the report to request a current update.'));
  }
  function showRefreshRetry(record) {
    record.status.replaceChildren(document.createTextNode('Refresh was not confirmed. The displayed figures are the earlier snapshot. '),
      button('Retry refresh',() => void refreshReport(record)));
  }
  async function review(record) {
    if (!current(record,true) || record.reviewing || record.reviewAttempted || !validProof(record.proof,record.marker)) return;
    record.reviewing = true; record.reviewAttempted = true; record.observer?.disconnect();
    const controller = new AbortController(); record.reviewController = controller;
    const timeout = setTimeout(() => controller.abort(),12000);
    try {
      const proof = record.proof;
      const data = await request(record,{action:'review',reference:record.marker.reference,result_hash:record.marker.result_hash,
        review_token:proof.token,review_generation:proof.generation},controller.signal);
      if (!current(record) || record.reviewController !== controller) return;
      if (data.reference?.id !== record.marker.reference.id || data.result_hash !== record.marker.result_hash
        || data.generation !== proof.generation || !Number.isFinite(Date.parse(data.reviewed_at))) throw new Error('Review acknowledgement could not be confirmed.');
      record.reviewed = true; record.proof = null;
      record.status.textContent = 'Available as Last report in Top of Mind.';
      window.dispatchEvent(new Event('vp3:music-performance-reviewed'));
    } catch (error) {
      if (!current(record) || record.reviewController !== controller) return;
      if ([401,403,404,410,419].includes(error.status)) { fail(record,error); return; }
      showReviewRetry(record);
    } finally {
      clearTimeout(timeout);
      if (record.reviewController === controller) {record.reviewController = null;record.reviewing = false;}
    }
  }
  function redactWorkspaceRecord(record) {
    record.controller?.abort(); record.reviewController?.abort(); record.observer?.disconnect();
    record.controller = record.reviewController = null; record.attempt++; record.refreshAttempt++;
    record.report = null; record.pending = null; record.proof = null; record.live = false;
    record.busy = record.reviewing = record.reviewed = record.reviewAttempted = false;
    const transcript = record.message.querySelector('.message-text');
    if (transcript) transcript.textContent = accessChangedMessage;
    record.card.removeAttribute('aria-busy'); record.card.dataset.performanceState = 'error';
    record.card.replaceChildren(node('h3','Music performance report'),node('p',accessChangedMessage,'vp3-performance-notice'));
    if (record.temporary) record.card.append(button('Close report',() => dispose(record)));
  }
  function invalidateWorkspace(record) {
    const key = workspaceKey(record.marker,record.workspaceId);
    if (!key) return false;
    workspaceAccess.set(key,{generation:++authorityVersion,blocked:true});
    for (const item of records) if (workspaceKey(item.marker,item.workspaceId) === key) redactWorkspaceRecord(item);
    window.dispatchEvent(new CustomEvent('vp3:music-performance-access-changed',{detail:{
      owner_user_id:record.marker.owner_user_id,agent_id:record.marker.agent_id,conversation_id:record.marker.conversation_id,
      workspace_id:record.workspaceId,generation:authorityVersion}}));
    return true;
  }
  function acceptWorkspace(record, report, startedGeneration) {
    record.workspaceId = report.workspace.id;
    const access = workspaceAccess.get(workspaceKey(record.marker,record.workspaceId));
    // A later successful read cannot authorize a response that began before
    // the known access change. Keep its generation after reauthorization.
    if (access && access.generation > startedGeneration) {redactWorkspaceRecord(record);return false;}
    if (access) access.blocked = false;
    return true;
  }
  function fail(record,error,retry) {
    if (!current(record)) { dispose(record); return; }
    if (error.status === 403 && invalidateWorkspace(record)) return;
    record.reviewController?.abort(); record.reviewController = null; record.reviewing = false;
    record.report = null; record.observer?.disconnect(); record.card.removeAttribute('aria-busy'); record.card.dataset.performanceState = 'error';
    record.card.replaceChildren(node('h3','Music performance report'),node('p',text(error.message) || 'This report could not be opened.','vp3-performance-notice'));
    if (retry && ![401,403,404,410,419].includes(error.status)) record.card.append(button('Retry report',retry));
    if (record.temporary) record.card.append(button('Close report',() => dispose(record)));
  }
  async function read(record) {
    if (!current(record)) {dispose(record);return;}
    record.controller?.abort(); const controller = new AbortController(); record.controller = controller; const attempt = ++record.attempt, startedAuthority = authorityVersion;
    record.report = null; record.card.replaceChildren(node('h3','Music performance report'),node('p','Opening the saved report…'));
    record.card.dataset.performanceState = 'loading'; record.card.setAttribute('aria-busy','true');
    const timeout = setTimeout(() => controller.abort(),15000);
    try {
      const data = await request(record,{action:'read',reference:record.marker.reference,result_hash:record.marker.result_hash},controller.signal);
      if (!current(record) || attempt !== record.attempt) return;
      if (!validReport(data.performance,record.marker)) throw new Error('The saved music report could not be verified.');
      if (!acceptWorkspace(record,data.performance,startedAuthority)) return;
      render(record,data.performance);
    } catch (error) { if (attempt === record.attempt) fail(record,error,() => void read(record)); }
    finally { clearTimeout(timeout); }
  }
  async function refreshReport(record) {
    if (!current(record,true) || record.busy) return;
    const action = record.report?.actions.find(value => value.type === 'refresh');
    if (!record.pending && !action) return;
    if (!record.pending) {
      const requestId = globalThis.crypto?.randomUUID?.();
      if (!uuid(requestId)) return;
      record.pending = {action:'report',request_id:requestId,view:action.view,selectors:copy(action.selectors)};
    }
    record.busy = true; const attempt = ++record.refreshAttempt, startedAuthority = authorityVersion;
    const controller = new AbortController(); record.controller?.abort(); record.controller = controller;
    record.reviewController?.abort(); record.reviewController = null; record.reviewing = false;
    record.observer?.disconnect(); record.proof = null;
    record.card.setAttribute('aria-busy','true');
    for (const control of record.card.querySelectorAll('button')) control.disabled = true;
    record.status.textContent = 'Refreshing the same report filters…';
    const timeout = setTimeout(() => controller.abort(),30000);
    try {
      const data = await request(record,record.pending,controller.signal);
      if (!current(record) || attempt !== record.refreshAttempt) return;
      const next = marker(data.performance);
      if (!next || !validReport(data.performance,next)) throw new Error('The refreshed report could not be verified.');
      if (!acceptWorkspace(record,data.performance,startedAuthority)) return;
      record.marker = next; record.pending = null; record.live = true; record.proof = data.music_performance_review_v1 || null;
      record.reviewed = false; record.reviewAttempted = false; render(record,data.performance);
    } catch (error) {
      if (!current(record) || attempt !== record.refreshAttempt) return;
      if ([401,403,404,410,419].includes(error.status)) {fail(record,error);return;}
      // Retry uses this exact frozen report request, even if its acknowledgement was lost.
      showRefreshRetry(record);
    } finally {
      clearTimeout(timeout);
      if (attempt === record.refreshAttempt) {
        record.busy = false;
        if (current(record)) {record.card.removeAttribute('aria-busy');for(const control of record.card.querySelectorAll('button'))control.disabled=false;}
      }
    }
  }
  function dispose(record) {
    record.controller?.abort(); record.reviewController?.abort(); record.observer?.disconnect(); record.card.remove();
    if (record.temporary) record.message.remove(); records.delete(record); attached.delete(record.message);
  }
  async function attach(message,value,options = {}) {
    const exact = marker(value);
    // Keep revocable figures inside the canonical card, not in a second static
    // transcript copy that could survive a later access failure or tab change.
    const transcript = message?.querySelector?.('.message-text');
    if (transcript) transcript.textContent = exact ? 'Music Workspace performance report' : 'This music performance report is unavailable in the current Chat.';
    if (!message?.isConnected || !exact) return null;
    const old = attached.get(message);
    const known = positive(value.workspace?.id) ? value.workspace.id : [...records].find(item =>
      item.marker.owner_user_id === exact.owner_user_id && item.marker.agent_id === exact.agent_id
      && item.marker.reference.id === exact.reference.id && item.marker.result_hash === exact.result_hash && positive(item.workspaceId))?.workspaceId || 0;
    if (old) dispose(old);
    const card = node('section','','vp3-music-performance'); card.setAttribute('aria-label','Artist performance report');
    (message.querySelector('.message-body') || message).append(card);
    const record = {message,card,marker:exact,workspaceId:known,report:null,attempt:0,controller:null,reviewController:null,observer:null,
      live:options.live === true,proof:options.music_performance_review_v1 || null,reviewed:false,reviewAttempted:false,reviewing:false,
      pending:null,busy:false,refreshAttempt:0,temporary:options.temporary === true};
    records.add(record); attached.set(message,record); await read(record); return current(record) ? record : null;
  }
  async function open(value) {
    const exact = marker(value), thread = document.getElementById('chatThread');
    if (!exact || !thread || runtime()?.isBusy?.() || !identityCurrent()) return false;
    runtime()?.showChatView?.();
    const origin = value.origin;
    const message = positive(origin?.message_id) && origin.conversation_id === exact.conversation_id
      ? thread.querySelector('[data-chat-message-id="'+origin.message_id+'"][data-chat-conversation-id="'+exact.conversation_id+'"]') : null;
    const host = message || node('article','','message assistant');
    if (!message) {
      const avatar = node('div','♫','message-avatar'); avatar.setAttribute('aria-hidden','true');
      const body = node('div','','message-body');
      body.append(node('div','Music Workspace','message-role'),node('div','','message-text'));
      host.append(avatar,body); thread.append(host);
    }
    const record = await attach(host,value,{live:false,temporary:!message});
    if (!record) {if(!message)host.remove();return false;}
    record.card.tabIndex = -1; record.card.focus({preventScroll:true}); record.card.scrollIntoView({block:'start'}); return true;
  }
  // Keep only the active uncertain turn. The original literal Chat 0 remains
  // part of its identity after a reload; received IDs never rewrite the key.
  const retryKey = 'vp3.music-performance.retry.v1:' + String(config.userId) + ':' + String(config.agentId);
  let pendingTurn = null;
  try { const saved = JSON.parse(sessionStorage.getItem(retryKey) || 'null');
    if (saved && uuid(saved.id) && saved.owner === Number(config.userId) && saved.agent === config.agentId
      && saved.binding === config.workingAttentionBinding && Number.isSafeInteger(saved.cid) && saved.cid >= 0
      && typeof saved.query === 'string' && saved.query.length <= 50000) pendingTurn = saved;
  } catch (_) {}
  function requestId(query,originalCid) {
    if (!identityCurrent() || !Number.isSafeInteger(originalCid) || originalCid < 0 || typeof query !== 'string') return undefined;
    const message = query.trim();
    if (!pendingTurn || pendingTurn.cid !== originalCid || pendingTurn.query !== message) {
      const key = globalThis.crypto?.randomUUID?.(); if (!uuid(key)) return undefined;
      pendingTurn = {id:key,owner:Number(config.userId),agent:config.agentId,binding:config.workingAttentionBinding,cid:originalCid,query:message};
      try { sessionStorage.setItem(retryKey,JSON.stringify(pendingTurn)); } catch (_) {}
    }
    return pendingTurn.id;
  }
  function completeRequest(requestId) {
    if (pendingTurn?.id !== requestId) return;
    pendingTurn = null; try { sessionStorage.removeItem(retryKey); } catch (_) {}
  }
  function clear() {for (const record of [...records]) dispose(record);workspaceAccess.clear();authorityVersion=0;}
  for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','pagehide']) window.addEventListener(event,clear);
  document.addEventListener('visibilitychange',() => {
    for (const record of [...records]) {
      if (!current(record)) {dispose(record);continue;}
      if (document.hidden) {record.controller?.abort();record.reviewController?.abort();record.reviewController=null;record.reviewing=false;
        record.observer?.disconnect();record.attempt++;record.refreshAttempt++;record.busy=false;
        record.report=null;record.card.replaceChildren(node('p','Reopen this tab to check access to the saved report.'));}
      else void read(record);
    }
  });
  window.VP3_MUSIC_PERFORMANCE_V1 = Object.freeze({attach,open,requestId,completeRequest,workspaceAvailable,authorityGeneration:() => authorityVersion});
})();
