(() => {
  'use strict';
  const cfg = window.VP3_GITHUB_WORKSPACE_V1;
  const root = document.querySelector('[data-github-workspace]');
  if (!cfg || !root) return;
  const liveView = () => !root.querySelector('[data-github-dashboard]') || root.dataset.githubActiveTab === 'watches';
  const $ = selector => root.querySelector(selector);
  const repo = $('[data-github-repository]'), cards = $('[data-github-cards]');
  const status = $('[data-github-status]'), events = $('[data-github-events]');
  const watches = $('[data-github-watches]'), health = $('[data-github-watch-health]');
  const watchHelp = $('[data-github-watch-help]'), watchMessage = $('[data-github-watch-message]');
  const escalationStatus = $('[data-github-escalation-status]'), escalationMessage = $('[data-github-escalation-message]');
  const callEditor = $('[data-github-call-editor]'), incidents = $('[data-github-incidents]');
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
  let escalation = null, choices = null, calls = null, reasons = {}, escalationFresh = false;
  let editor = null, reviewing = false, reviewSequence = 0;
  const triggerLabels = {failure: 'Failed checks', conflict: 'Merge conflicts', changes_requested: 'Requested review changes', checks_passed: 'Checks passed', merged: 'Merged'};
  const categoryLabel = value => triggerLabels[value] || 'GitHub update';
  const fallbackReasons = {
    upgrade_required: 'Run Database Upgrade to enable GitHub priority calls.',
    policy_disabled: 'Calls are off for this watch.', off: 'Calls are off for this watch.', binding_changed: 'The saved phone route or calling preferences changed. Review this policy again.', incident_closed: 'This incident is no longer open.', access_changed: 'Repository access changed. Review the connection and resume this watch.',
    grant_changed: 'Repository permissions changed. Review this watch again.', watch_inactive: 'Resume this watch before enabling calls.',
    watch_changed: 'The saved watch changed. Review its current settings.', incident_changed: 'This incident changed. Refresh its current state.',
    acknowledged: 'You acknowledged this incident. It will not request a call.', snoozed: 'This incident is snoozed.',
    below_threshold: 'The incident priority is below your attention threshold.', trigger_disabled: 'Calls are off for this trigger.',
    source_required: 'Waiting for a fresh server check.', source_unavailable: 'Current source or call settings could not be verified.'
  };
  const reasonLabel = reason => reasons[reason] || fallbackReasons[reason] || 'Review the current source and call settings.';

  function stop() {
    generation++; busy = false; clearTimeout(timer); controller?.abort();
    controls();
  }
  function clearPrivate() {
    cards.replaceChildren(); events.replaceChildren(); watches.replaceChildren();
    monitoring = null; state = null; repo.replaceChildren();
    escalation = null; choices = null; calls = null; escalationFresh = false;
    editor = null; reviewSequence++; callEditor.replaceChildren(); callEditor.hidden = true; incidents.replaceChildren();
    escalationStatus.textContent = 'Priority and call details are hidden until your account access is verified.';
    escalationStatus.dataset.state = 'unavailable';
    health.textContent = 'Reload your account and GitHub connection to verify monitoring.';
    watchHelp.textContent = 'Saved watch details are hidden until your current access is verified.';
  }
  function controls() {
    const locked = mutation || reviewing;
    root.setAttribute('aria-busy', String(busy || locked));
    for (const button of root.querySelectorAll('[data-github-watch-action]')) {
      button.disabled = locked || button.dataset.unavailable === 'true';
    }
    for (const element of root.querySelectorAll('[data-github-escalation-action]')) element.disabled = locked || element.dataset.unavailable === 'true';
    for (const element of callEditor.querySelectorAll('input,select')) element.disabled = locked;
    repo.disabled = locked;
    $('[data-github-refresh]').disabled = locked;
    $('[data-github-pause]').disabled = locked;
    $('[data-github-prev]').disabled = locked || page === 1;
    $('[data-github-next]').disabled = locked || !next;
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
        const investigation = watch.record.investigation;
        if (investigation?.head === watch.record.head && investigation.summary) {
          article.append(node('h4','Failure investigation'),node('p',investigation.summary),node('p',investigation.next_step));
          article.append(node('p',(investigation.coverage === 'partial' ? 'Limited evidence. ' : 'Bounded evidence. ') + (investigation.raw_logs_read ? 'Job-log sample read; raw text is not retained. ' : 'Raw job logs unavailable. ') + 'Findings are provisional.','pr-muted'));
          if (investigation.candidate_files?.length) article.append(node('p','Candidate changed files: ' + investigation.candidate_files.join(', ')));
          if (investigation.previous_successes?.length) article.append(node('p','Prior successful runs: ' + investigation.previous_successes.map(item => String(item.run_id) + ' · ' + String(item.head).slice(0,12)).join(', '),'pr-muted'));
          for (const job of investigation.jobs || []) {
            if (Number.isSafeInteger(job.run_id) && job.run_id>0 && Number.isSafeInteger(job.job_id) && job.job_id>0 && /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(watch.repository)) article.append(link('View failed job ' + job.job_id,'https://github.com/' + watch.repository + '/actions/runs/' + job.run_id + '/job/' + job.job_id));
          }
        }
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
      const settings = actionButton('Priority & calls', () => openCallEditor(watch.id), !escalationFresh || !escalation?.available);
      settings.setAttribute('aria-expanded', String(editor?.watchId === watch.id));
      settings.setAttribute('aria-controls', 'github-call-settings'); actions.append(settings);
      const policy = escalation?.policies?.find(item => item.watch_id === watch.id);
      if (policy) article.append(node('p', (policy.importance[0].toUpperCase() + policy.importance.slice(1)) + ' importance · Owner calls ' + (policy.enabled ? policy.needs_review ? 'need review' : 'enabled' : 'off'), 'github-call-summary'));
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
  function actionButton(text, callback, unavailable = false) {
    const button = node('button', text, 'button'); button.type = 'button';
    button.dataset.githubEscalationAction = 'true'; button.dataset.unavailable = String(unavailable);
    button.disabled = mutation || reviewing || unavailable;
    button.addEventListener('click', callback);
    return button;
  }
  function selectedWatch(id) { return monitoring?.watches?.find(watch => watch.id === id); }
  function selectedPolicy(id) { return escalation?.policies?.find(policy => policy.watch_id === id); }
  function routeSummary(preferences) {
    if (!preferences?.masked_destination) return 'Save your owner phone number and calling preferences in Account settings.';
    const limits = preferences.limits || preferences;
    return preferences.masked_destination + ' · ' + limits.window_start + '–' + limits.window_end + ' ' + limits.timezone
      + ' · Up to ' + limits.max_calls_per_day + ' calls per day · At least ' + limits.min_gap_minutes
      + ' minutes apart · Up to ' + limits.max_duration_seconds + ' seconds per call';
  }
  function editorKey() {
    return editor ? JSON.stringify([editor.watchId, editor.watchRevision, editor.policyRevision, editor.githubRevision, editor.draft]) : '';
  }
  function invalidateReview() {
    if (!editor) return;
    editor.review = null; reviewSequence++;
  }
  function markEscalationsStale() {
    escalationFresh = false; invalidateReview();
    escalationStatus.dataset.state = 'unavailable';
    escalationStatus.textContent = 'Priority and call activity could not be refreshed. Displayed details are from the last successful read.';
    incidents.dataset.stale = 'true';
    for (const button of incidents.querySelectorAll('button')) { button.dataset.unavailable = 'true'; button.disabled = true; }
    if (editor) { editor.stale = true; refreshEditorReview(); }
    renderWatches();
  }
  function renderCallReceipt(article, call) {
    const states = {prepared: 'Prepared; not yet submitted', submitting: 'Submission reserved; acceptance not confirmed', submitted: 'Carrier accepted the call', uncertain: 'Carrier acceptance is uncertain', blocked: 'Stopped before submission', missed: 'Dialing window missed', ended: 'Call ended'};
    article.append(node('p', 'Call: ' + (states[call.state] || 'Current call outcome unavailable'), 'github-call-outcome'));
    if (call.reason) article.append(node('p', reasonLabel(call.reason), 'pr-muted'));
    if (call.dial_deadline_epoch > 0) article.append(node('p', 'Dialing deadline: ' + date(call.dial_deadline_epoch), 'pr-muted'));
    if (call.call_expires_epoch > 0) article.append(node('p', 'Conversation limit: ' + date(call.call_expires_epoch), 'pr-muted'));
    const delivered = call.call_chat_state === 'delivered' && Number(call.call_chat_message_id) > 0;
    article.append(node('p', delivered ? 'Private Chat receipt: delivered to the saved conversation.'
      : call.call_chat_state === 'deferred' ? 'Private Chat receipt: deferred. The call outcome is retained.'
      : 'Private Chat receipt: awaiting delivery confirmation.', 'github-call-receipt'));
    if (!delivered && call.call_chat_reason) article.append(node('p', reasonLabel(call.call_chat_reason), 'pr-muted'));
  }
  function renderIncidents() {
    incidents.replaceChildren(); incidents.dataset.stale = 'false';
    const seenCalls = new Set();
    for (const incident of escalation?.incidents || []) {
      const article = node('article', undefined, 'github-incident'); article.dataset.incidentId = incident.id;
      article.dataset.incidentState = incident.state;
      article.append(node('h4', categoryLabel(incident.category)));
      const watch = selectedWatch(incident.watch_id);
      if (incident.access_current && watch?.access_current) article.append(node('p', watch.repository + ' #' + watch.number, 'pr-muted'));
      else article.append(node('p', 'Saved GitHub incident · source details unavailable', 'pr-muted'));
      const priority = incident.priority || {};
      const badge = node('span', 'Priority ' + (priority.score ?? 'unavailable') + '/100', 'pr-badge'); article.append(badge);
      const parts = (priority.reasons || []).map(part => {
        const label = ({failure: 'Failed checks', conflict: 'Merge conflict', changes_requested: 'Requested changes', normal: 'Normal importance', high: 'High importance', critical: 'Critical importance', importance_normal: 'Normal importance', importance_high: 'High importance', importance_critical: 'Critical importance', checks_passed: 'Checks passed', merged: 'Merged'})[part.code];
        return label ? label + ' ' + (part.points >= 0 ? '+' : '') + part.points : null;
      }).filter(Boolean);
      if (parts.length) article.append(node('p', parts.join(' · '), 'pr-muted'));
      if (['checks_passed', 'merged'].includes(incident.category)) article.append(node('p', 'Completion trigger: independent of the attention threshold.', 'pr-muted'));
      if (incident.access_current && incident.head_sha) article.append(node('p', 'Head ' + incident.head_sha.slice(0, 12), 'pr-muted'));
      article.append(node('p', ({open: 'Open', resolved: 'Resolved', superseded: 'Superseded by a newer source'})[incident.state] || 'Unavailable'));
      article.append(node('p', 'First observed: ' + date(incident.first_observed_epoch), 'pr-muted'));
      if (incident.acknowledged_epoch > 0) article.append(node('p', 'Acknowledged: ' + date(incident.acknowledged_epoch)));
      if (incident.snooze_until > 0) article.append(node('p', 'Snoozed until: ' + date(incident.snooze_until)));
      if (incident.call) { seenCalls.add(incident.call.id); renderCallReceipt(article, incident.call); }
      else if (incident.call_readiness) {
        const readiness = incident.call_readiness;
        article.append(node('p', reasonLabel(readiness.reason), 'github-call-readiness'));
        if (readiness.next_eligible_epoch > 0) article.append(node('p', 'Next eligible time: ' + date(readiness.next_eligible_epoch), 'pr-muted'));
      }
      if (incident.state === 'open') {
        const fields = {incident_id: incident.id, incident_revision: incident.revision};
        const actions = node('div', undefined, 'github-watch-actions');
        if (!incident.acknowledged_epoch) actions.append(actionButton('Acknowledge', () => void mutate('incident_control', {...fields, operation: 'acknowledge'}), !escalationFresh));
        const snooze = node('select'); snooze.setAttribute('aria-label', 'Snooze ' + categoryLabel(incident.category));
        for (const [minutes, label] of [[15, '15 minutes'], [60, '1 hour'], [480, '8 hours'], [1440, '1 day'], [10080, '7 days']]) {
          const option = node('option', label); option.value = String(minutes); snooze.append(option);
        }
        snooze.value = '60'; actions.append(snooze, actionButton('Snooze', () => void mutate('incident_control', {...fields, operation: 'snooze', snooze_minutes: Number(snooze.value)}), !escalationFresh));
        if (incident.acknowledged_epoch > 0 || incident.snooze_until > 0) actions.append(actionButton('Resume incident', () => void mutate('incident_control', {...fields, operation: 'resume'}), !escalationFresh));
        article.append(actions);
      }
      incidents.append(article);
    }
    // A removed watch cannot erase a carrier or private-Chat receipt already recorded.
    for (const call of calls?.calls || []) {
      if (seenCalls.has(call.id)) continue;
      const article = node('article', undefined, 'github-incident'); article.dataset.callId = call.id;
      article.append(node('h4', 'Retained GitHub call receipt')); renderCallReceipt(article, call); incidents.append(article);
    }
    if (!incidents.childElementCount) incidents.append(node('p', escalation?.available
      ? 'No recorded incidents or call requests yet. A fresh background check records eligible changes.'
      : 'Incident and call activity will be available after Database Upgrade.', 'pr-muted'));
  }
  function openCallEditor(watchId, focus = true) {
    const watch = selectedWatch(watchId), policy = selectedPolicy(watchId);
    if (!watch || !policy || !escalationFresh) return;
    const hasRoute = Number(policy.conversation_id) > 0;
    editor = {watchId, watchRevision: watch.revision, policyRevision: policy.revision, githubRevision: state?.revision || '',
      choiceKey: JSON.stringify(choices), review: null, dirty: false, stale: false, reloadAfterRead: false,
      draft: {enabled: policy.enabled === true, importance: policy.importance, min_priority: policy.min_priority,
        triggers: {...policy.triggers}, selected_agent_id: hasRoute ? policy.selected_agent_id : null,
        conversation_id: hasRoute ? policy.conversation_id : null, number_id: hasRoute ? policy.number_id : null}};
    reviewSequence++; renderCallEditor(); renderWatches();
    if (focus) { callEditor.scrollIntoView({block: 'start', behavior: 'smooth'}); callEditor.querySelector('h3')?.focus({preventScroll: true}); }
  }
  function formField(label, control) {
    control.setAttribute('aria-label', label);
    const element = node('label', label);
    if (control.type === 'checkbox') { element.className = 'github-checkbox'; element.prepend(control); }
    else element.append(control);
    return element;
  }
  function formSelect(field, rows, empty = null) {
    const select = node('select'); select.dataset.callField = field;
    if (empty !== null) { const option = node('option', empty); option.value = ''; select.append(option); }
    for (const row of rows) { const option = node('option', row.label); option.value = String(row.id); select.append(option); }
    select.value = editor.draft[field] === null ? '' : String(editor.draft[field]); return select;
  }
  function renderCallEditor() {
    if (!editor) { callEditor.hidden = true; callEditor.replaceChildren(); return; }
    const watch = selectedWatch(editor.watchId), policy = selectedPolicy(editor.watchId);
    callEditor.replaceChildren(); callEditor.hidden = false; callEditor.id = 'github-call-settings';
    const form = node('form', undefined, 'github-call-settings'); form.noValidate = true;
    form.addEventListener('submit', event => event.preventDefault());
    const heading = node('h3', watch?.access_current ? 'Priority & calls · PR #' + watch.number : 'Priority & calls · saved watch'); heading.tabIndex = -1; form.append(heading);
    const enabled = node('input'); enabled.type = 'checkbox'; enabled.dataset.callField = 'enabled'; enabled.checked = editor.draft.enabled;
    form.append(formField('Call me about this watch', enabled));
    form.append(node('p', 'Enabling calls authorizes the selected triggers for this watch. Reviews and page refreshes do not place a call. The server checks current evidence, your calling hours and availability before dialing.', 'pr-muted'));
    const priorities = node('fieldset'); priorities.append(node('legend', 'Priority & triggers'));
    priorities.append(formField('Importance', formSelect('importance', [{id: 'normal', label: 'Normal (+0)'}, {id: 'high', label: 'High (+15)'}, {id: 'critical', label: 'Critical (+25)'}])));
    const threshold = node('input'); threshold.type = 'number'; threshold.min = '0'; threshold.max = '100'; threshold.step = '1'; threshold.value = editor.draft.min_priority; threshold.dataset.callField = 'min_priority';
    priorities.append(formField('Minimum attention priority (0–100)', threshold));
    priorities.append(node('p', 'Failed checks start at 70, conflicts at 75 and requested changes at 60. Importance adds points, up to 100.', 'pr-muted'));
    for (const [name, label] of Object.entries(triggerLabels)) {
      const input = node('input'); input.type = 'checkbox'; input.dataset.callTrigger = name; input.checked = editor.draft.triggers[name] === true;
      priorities.append(formField(label, input));
    }
    priorities.append(node('p', 'Checks passed and Merged are completion triggers: they work independently of the attention threshold. Checks passed does not confirm all merge approvals or branch rules.', 'pr-muted'));
    form.append(priorities);
    const route = node('fieldset'); route.append(node('legend', 'Private conversation & owner phone'));
    route.append(formField('Agent', formSelect('selected_agent_id', (choices?.agents || []).map(item => ({id: item.id, label: item.name})), 'Choose a private Agent')));
    route.append(formField('Private conversation', formSelect('conversation_id', (choices?.conversations || []).filter(item => item.agent_id === editor.draft.selected_agent_id).map(item => ({id: item.id, label: item.title || 'Private conversation'})), 'Choose an existing conversation')));
    // Main Agent can explicitly use an assigned private line. Named Agents keep their exact line scope.
    route.append(formField('Assigned outbound line', formSelect('number_id', (choices?.numbers || []).filter(item => editor.draft.selected_agent_id === 0 || item.agent_id === editor.draft.selected_agent_id).map(item => ({id: item.id, label: item.label})), 'Choose an assigned line')));
    route.append(node('p', routeSummary(choices?.preferences), 'github-phone-summary'));
    if (!choices?.ready) route.append(node('p', reasonLabel(choices?.reason), 'github-call-readiness'));
    route.append(node('p', 'Calls use the owner number saved in Account. Repository details and call receipts stay in the selected private conversation. Recording and transcription disclosure applies.', 'pr-muted'));
    form.append(route);
    if (policy?.enabled && policy.needs_review) form.append(node('p', 'Saved calls need review: ' + reasonLabel(policy.reason), 'github-call-readiness'));
    const review = node('div', undefined, 'github-call-review'); review.dataset.callReview = 'true'; review.setAttribute('role', 'status'); review.setAttribute('aria-live', 'polite'); form.append(review);
    const actions = node('div', undefined, 'github-watch-actions');
    const reviewButton = actionButton('Review call settings', () => void reviewCallSettings()); reviewButton.dataset.callReviewButton = 'true';
    const saveButton = actionButton('Save call settings', () => void saveCallSettings()); saveButton.dataset.callSaveButton = 'true';
    const reload = actionButton('Reload saved settings', () => openCallEditor(editor.watchId, false)); reload.dataset.callReloadButton = 'true';
    actions.append(reviewButton, saveButton, reload, actionButton('Close settings', () => {
      const id = editor.watchId; editor = null; reviewSequence++; callEditor.hidden = true; callEditor.replaceChildren(); renderWatches();
      watches.querySelector('[data-watch-id="' + id + '"] [data-github-escalation-action]')?.focus();
    }));
    form.append(actions); callEditor.append(form);
    form.addEventListener('input', event => {
      const target = event.target;
      if (!editor || !target.dataset.callField && !target.dataset.callTrigger) return;
      const field = target.dataset.callField;
      if (target.dataset.callTrigger) editor.draft.triggers[target.dataset.callTrigger] = target.checked;
      else editor.draft[field] = field === 'enabled' ? target.checked : field === 'importance' ? target.value : target.value === '' ? null : Number(target.value);
      editor.dirty = true; invalidateReview();
      if (field === 'selected_agent_id') {
        editor.draft.conversation_id = null; editor.draft.number_id = null;
        renderCallEditor(); callEditor.querySelector('[data-call-field="selected_agent_id"]').focus();
      } else refreshEditorReview();
    });
    refreshEditorReview();
  }
  function refreshEditorReview() {
    if (!editor) return;
    const review = callEditor.querySelector('[data-call-review]');
    const draft = editor.draft, watch = selectedWatch(editor.watchId);
    const validPriority = Number.isInteger(draft.min_priority) && draft.min_priority >= 0 && draft.min_priority <= 100;
    const validTriggers = Object.values(draft.triggers).some(value => value === true);
    const validRoute = Number.isInteger(draft.selected_agent_id) && draft.selected_agent_id >= 0 && draft.conversation_id > 0 && draft.number_id > 0;
    const canReview = escalationFresh && !editor.stale && !editor.reloadAfterRead && draft.enabled && validPriority && validTriggers && validRoute && watch?.access_current && watch.status === 'active' && state?.agent_read;
    review.replaceChildren();
    if (editor.stale) review.append(node('p', 'Saved settings or access changed. Reload saved settings before saving this draft.'));
    else if (editor.review?.key === editorKey()) {
      const current = editor.review.public;
      review.append(node('h4', current.ready ? 'Reviewed call route' : 'Call route needs attention'));
      review.append(node('p', current.ready ? routeSummary(current) : reasonLabel(current.reason)));
      if (current.ready) {
        const agent = choices.agents.find(item => item.id === draft.selected_agent_id), chat = choices.conversations.find(item => item.id === draft.conversation_id);
        review.append(node('p', (agent?.name || 'Selected Agent') + ' · ' + (chat?.title || 'Selected private conversation') + ' · ' + current.assigned_line_label));
        const attention = ['failure', 'conflict', 'changes_requested'].filter(name => draft.triggers[name]).map(categoryLabel);
        const completion = ['checks_passed', 'merged'].filter(name => draft.triggers[name]).map(categoryLabel);
        review.append(node('p', attention.length ? attention.join(', ') + ' at priority ' + draft.min_priority + ' or above.' : 'No attention triggers selected.'));
        if (completion.length) review.append(node('p', completion.join(', ') + ': independent of the attention threshold.'));
        review.append(node('p', 'This review has not enabled calls. Save to apply these settings.', 'pr-muted'));
      }
    } else review.append(node('p', !draft.enabled ? 'Calls will remain off. You can save importance and triggers without enabling calls.' : !validPriority ? 'Enter a whole-number priority from 0 to 100.' : !validTriggers ? 'Choose at least one call trigger.' : !watch?.access_current || watch.status !== 'active' ? 'Resume this watch with current repository access before enabling calls.' : !state?.agent_read ? 'Enable GitHub Agent reading in Connections before reviewing calls.' : !validRoute ? 'Choose a private Agent, an existing conversation and an assigned line to review.' : 'Review the selected route, hours and triggers before saving.'));
    const reviewed = editor.review?.key === editorKey() && editor.review.public.ready && /^[a-f0-9]{64}$/.test(editor.review.public.binding_revision || '');
    const readyToSave = escalationFresh && !editor.stale && !editor.reloadAfterRead && validPriority && (!draft.enabled || validTriggers && reviewed);
    for (const [selector, unavailable] of [['[data-call-review-button]', !canReview], ['[data-call-save-button]', !readyToSave], ['[data-call-reload-button]', !escalationFresh]]) {
      const button = callEditor.querySelector(selector); if (button) button.dataset.unavailable = String(unavailable);
    }
    controls();
  }
  function synchronizeEditor() {
    if (!editor) return;
    const watch = selectedWatch(editor.watchId), policy = selectedPolicy(editor.watchId);
    if (!watch || !policy) { editor = null; callEditor.hidden = true; callEditor.replaceChildren(); return; }
    if (editor.reloadAfterRead) { openCallEditor(editor.watchId, false); return; }
    if (editor.watchRevision !== watch.revision || editor.policyRevision !== policy.revision || editor.githubRevision !== (state?.revision || '') || editor.choiceKey !== JSON.stringify(choices)) {
      editor.stale = true; invalidateReview(); renderCallEditor();
    } else refreshEditorReview();
  }
  async function reviewCallSettings() {
    if (!editor || mutation || reviewing || !escalationFresh || editor.stale) return;
    const key = editorKey(), sequence = ++reviewSequence, draft = {...editor.draft};
    reviewing = true; stop(); const gen = generation; controls();
    escalationMessage.hidden = false; escalationMessage.textContent = 'Verifying the private conversation, owner phone and assigned line…';
    try {
      const result = await api('escalation_review', {watch_id: editor.watchId, watch_revision: editor.watchRevision, github_revision: editor.githubRevision,
        selected_agent_id: draft.selected_agent_id, conversation_id: draft.conversation_id, number_id: draft.number_id}, true);
      if (disposed || gen !== generation || sequence !== reviewSequence || editorKey() !== key) return;
      editor.review = {key, public: result.review};
      escalationMessage.textContent = result.review.ready ? 'Route reviewed. Save call settings to apply your choices.' : reasonLabel(result.review.reason);
    } catch (error) {
      if (disposed || gen !== generation) return;
      if (error.clear) clearPrivate();
      escalationMessage.textContent = error.name === 'AbortError' || !error.status ? 'The review response was interrupted. Review again before saving.' : error.message;
    } finally {
      reviewing = false; refreshEditorReview(); controls();
      if (gen !== generation && !document.hidden && !disposed) void update(true);
      else if (!paused && !document.hidden && !disposed) timer = setTimeout(() => void update(), 90000);
    }
  }
  async function saveCallSettings() {
    if (!editor || mutation || reviewing || editor.stale || editor.reloadAfterRead || !escalationFresh) return;
    const draft = editor.draft;
    if (!Number.isInteger(draft.min_priority) || draft.min_priority < 0 || draft.min_priority > 100) return;
    const fields = {watch_id: editor.watchId, watch_revision: editor.watchRevision, expected_revision: editor.policyRevision,
      enabled: draft.enabled, importance: draft.importance, min_priority: draft.min_priority, triggers: {...draft.triggers}};
    if (draft.enabled) {
      if (editor.review?.key !== editorKey() || !editor.review.public.ready) return;
      Object.assign(fields, {github_revision: editor.githubRevision, binding_revision: editor.review.public.binding_revision,
        selected_agent_id: draft.selected_agent_id, conversation_id: draft.conversation_id, number_id: draft.number_id});
    }
    editor.reloadAfterRead = true; refreshEditorReview(); await mutate('escalation_save', fields);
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
    if (mutation || reviewing || disposed) return;
    mutation = true; stop(); controls();
    const escalationAction = action === 'escalation_save' || action === 'incident_control';
    const message = escalationAction ? escalationMessage : watchMessage;
    message.hidden = false; message.textContent = escalationAction ? 'Saving your priority and call controls…' : 'Saving your watch…';
    try {
      await api(action, fields, true);
      if (disposed) return;
      message.textContent = action === 'escalation_save' ? (fields.enabled ? 'Call settings saved. Current incident and call state will be verified below.' : 'Calls are off. Priority and trigger settings are saved.')
        : action === 'incident_control' ? ({acknowledge: 'Incident acknowledged.', snooze: 'Incident snoozed.', resume: 'Incident resumed. Current call eligibility will be checked by the server.'})[fields.operation]
        : action === 'watch_create' ? 'Watch saved. Background monitoring health is shown above.'
        : fields.operation === 'pause' ? 'Watch paused. No new checks will be scheduled for it.'
        : fields.operation === 'stop' ? 'Watch stopped.' : fields.operation === 'remove' ? 'Saved watch removed. GitHub and conversation history are unchanged.' : 'Watch resumed. The next server check is pending.';
    } catch (error) {
      if (disposed) return;
      if (error.clear) clearPrivate();
      message.textContent = error.name === 'AbortError' || !error.status
        ? 'The save response was interrupted. Refresh to verify the saved ' + (escalationAction ? 'settings' : 'watch') + ' before retrying.' : error.message;
    } finally {
      mutation = false; controls();
      // Re-read owner-bound state instead of displaying a possibly outdated mutation response.
      if (!disposed && !document.hidden) await update(true);
    }
  }
  async function update(force = false) {
    if (busy || mutation || reviewing || disposed || paused && !force || document.hidden || !liveView()) return;
    busy = true; const gen = ++generation; clearTimeout(timer);
    let monitoringRefreshed = false, escalationsRefreshed = false;
    controls();
    try {
      status.textContent = 'Reading your GitHub connection…';
      const old = repo.value, nextState = (await api('state')).state;
      if (gen !== generation) return;
      if (state && state.revision !== nextState.revision) {
        cards.replaceChildren(); events.replaceChildren(); watches.replaceChildren(); monitoring = null;
        escalation = null; choices = null; calls = null; escalationFresh = false; editor = null; reviewSequence++;
        incidents.replaceChildren(); callEditor.replaceChildren(); callEditor.hidden = true;
      }
      state = nextState;
      repo.replaceChildren(...state.repositories.map(repository => { const option = node('option', repository.full_name); option.value = String(repository.id); return option; }));
      if (state.repositories.some(repository => String(repository.id) === old)) repo.value = old;
      monitoring = (await api('watches')).monitoring;
      if (gen !== generation) return;
      renderWatches();
      monitoringRefreshed = true;
      try {
        const data = await api('escalation_state');
        if (gen !== generation) return;
        escalation = data.escalation; choices = data.choices; calls = data.calls; reasons = data.reasons || {};
        escalationFresh = true; escalationsRefreshed = true;
        escalationStatus.dataset.state = escalation.available ? 'current' : 'unavailable';
        escalationStatus.textContent = !escalation.available ? 'Run Database Upgrade to enable GitHub priority calls. Saved watches and pull request browsing remain available.'
          : 'Saved settings and call activity refreshed at ' + new Date().toLocaleTimeString() + '. Calls follow each watch’s explicit settings.';
        renderIncidents(); synchronizeEditor(); renderWatches();
      } catch (error) {
        if (gen !== generation || disposed) return;
        if (error.clear) throw error;
        markEscalationsStale();
      }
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
        else {
          if (!escalationsRefreshed) markEscalationsStale();
          if (!monitoringRefreshed) markMonitoringStale();
        }
        status.textContent = error.name === 'AbortError' ? 'This refresh timed out. Retry to verify current GitHub information.' : error.message;
      }
    } finally {
      if (gen === generation) {
        busy = false; controls(); $('[data-github-page]').textContent = 'Page ' + page;
        if (!paused && !document.hidden && !disposed && liveView()) timer = setTimeout(() => void update(), 90000);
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
  root.addEventListener('vp3:github-view', () => { stop(); clearPrivate(); if (liveView()) void update(true); });
  window.addEventListener('pagehide', () => { disposed = true; stop(); });
  void update();
})();
