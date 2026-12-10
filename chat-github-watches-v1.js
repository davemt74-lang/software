(() => {
  'use strict';
  if (window.VP3ChatGitHubWatches?.version === 1) return;
  const cfg = window.VP3_CHAT_GITHUB_WATCHES_V1, thread = document.getElementById('chatThread');
  if (!cfg || !thread) return;
  const account = Object.freeze({owner:String(cfg.ownerKey || ''),agent:Number(cfg.agentId || 0),csrf:String(cfg.csrf || ''),
    binding:String(cfg.workingAttentionBinding || ''),endpoint:String(cfg.endpoint || '')});
  const hex = (value,length = 32) => typeof value === 'string' && new RegExp('^[a-f0-9]{' + length + '}$').test(value);
  const integer = value => Number.isSafeInteger(value) && value >= 0;
  const positive = value => integer(value) && value > 0;
  const runtime = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const conversation = () => Number(runtime()?.conversationId?.() || 0);
  function localUrl(value,path) {
    try { const url = new URL(value,location.href);return url.origin === location.origin && /^https?:$/.test(url.protocol)
      && !url.username && !url.password && !url.search && !url.hash && url.pathname.endsWith(path) ? url.href : ''; } catch { return ''; }
  }
  const address = localUrl(account.endpoint,'/api/chat-github-watches-v1.php');
  const workspace = localUrl(String(cfg.workspaceUrl || ''),'/github-workspace.php');
  if (!address || !account.owner || !account.csrf || !account.binding) return;
  const node = (tag,text,cls) => { const element = document.createElement(tag);if (text !== undefined) element.textContent = text;if (cls) element.className = cls;return element; };
  const button = (text,action,handler) => { const element = node('button',text,'vp3-gh-watch-button');element.type = 'button';element.dataset.githubWatchAction = action;
    if (handler) element.addEventListener('click',handler);return element; };
  const terminal = value => ['completed','rejected','canceled','expired'].includes(value);
  const date = value => positive(value) ? new Date(value * 1000).toLocaleString() : 'Not yet';
  const reasons = {mixed_group:'Watching requires a reviewed group containing only GitHub PRs. This mixed group can still be used for analysis.',
    upgrade_required:'Run Database Upgrade before saving GitHub watch cards.',storage_unavailable:'Saved watch storage is unavailable. Check the original request before trying again.',
    access_changed:'GitHub access changed. Review the current connection and selection.',source_changed:'The PR evidence changed. Review the sources again before creating a new watch request.',
    review_changed:'The saved watches or connection changed. Review the selection again.',capacity_exceeded:'The saved-watch limit has been reached. Remove a stopped watch before reviewing this request again.',
    watch_limit:'The saved-watch limit has been reached. Remove a stopped watch before reviewing this request again.',
    capacity_reached:'The saved-watch limit has been reached. Remove a stopped watch before reviewing this request again.',
    chat_unavailable:'The original private Chat is unavailable.',private_chat_required:'Open the original private Agent Chat.',
    card_unavailable:'The original Chat card is unavailable.',projection_pending:'The background card update is pending.',
    verification_failed:'The selected PR evidence could not be verified. Review the sources and try a new request.',
    expired:'This request expired before it could save any watches.',request_expired:'This request expired before it could save any watches.',
    canceled:'The unfinished request was canceled.',request_canceled:'The unfinished request was canceled.',canceled_by_owner:'The unfinished request was canceled before any watches or card were created.',
    verification_expired:'This request expired before any watches or card were created. Review the selection to start a new request.',
    connection_unavailable:'Connect GitHub and review its permissions before saving watches.',updates_disabled:'Enable GitHub updates in Connections before saving watches.'};
  const reasonText = (value,fallback) => reasons[value] || fallback || 'Review the current selection and connection before trying again.';
  function identity() {
    const live = window.STONEFELLOW_CHAT,current = window.VP3_CHAT_GITHUB_WATCHES_V1;
    return Boolean(live && current && String(live.userId) === account.owner && Number(live.agentId || 0) === account.agent
      && String(live.csrf || '') === account.csrf && String(live.workingAttentionBinding || '') === account.binding
      && String(current.ownerKey) === account.owner && Number(current.agentId || 0) === account.agent
      && String(current.csrf || '') === account.csrf && String(current.workingAttentionBinding || '') === account.binding
      && String(current.endpoint || '') === account.endpoint);
  }
  function scopeCurrent(cid) { return identity() && positive(cid) && cid === conversation() && !window.VP3ParticipantContinuity?.selectedContext?.(); }
  function ready(cid = conversation()) { const chat = runtime();return scopeCurrent(cid) && chat?.isReady?.() && !chat.isBusy?.()
    && !chat.isRestoring?.() && !chat.hasInitiativeReply?.() && thread.dataset.view === 'chat'; }
  function boundCurrent(bound) { try { return ready(bound?.conversationId) && String(bound.ownerKey) === account.owner && bound.agentId === account.agent && bound.isCurrent() === true; } catch { return false; } }
  const reads = new Set(), mounted = new Map(), versionFloor = new Map(), watchBusy = new Set(), pendingMutations = new Map();
  let editor = null, epoch = 0, authorityGeneration = 0, refreshing = false, refreshAgain = false, refreshCursor = 0, lastRefresh = 0;
  const notice = text => runtime()?.showTurnNotice?.(text);
  const errorText = error => String(error?.message || 'The saved watch state could not be confirmed.').slice(0,600);
  function requestScope(cid) { return {owner_key:account.owner,agent_id:account.agent,conversation_id:cid}; }
  async function api(action,fields,cid,{signal,mutating = false} = {}) {
    const authorityAtRequest = authorityGeneration,controller = new AbortController(), abort = () => controller.abort();
    if (!mutating) reads.add(controller);
    signal?.addEventListener('abort',abort,{once:true});const timeout = setTimeout(abort,mutating ? 45000 : 20000);
    try {
      if (!identity() || signal?.aborted) throw new DOMException('Chat changed.','AbortError');
      const response = await fetch(address,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':account.binding},
        body:JSON.stringify({action,...requestScope(cid),csrf_token:account.csrf,...fields})});
      const data = await response.json().catch(() => null);
      if (!mutating && authorityAtRequest !== authorityGeneration) throw new DOMException('GitHub access changed.','AbortError');
      if (!response.ok || data?.ok !== true) throw Object.assign(new Error(data?.error || 'The watch request could not be confirmed. Check its saved status.'),{status:response.status});
      if (data.owner_key !== account.owner || data.agent_id !== account.agent || data.conversation_id !== cid) throw new Error('The watch response did not match its original private Chat.');
      return data;
    } finally { clearTimeout(timeout);signal?.removeEventListener('abort',abort);reads.delete(controller); }
  }
  function storageKey(cid) { return 'vp3:github-watch-request:' + account.owner + ':' + account.agent + ':' + cid; }
  function validPayload(value) { return value && hex(value.source_group_id) && hex(value.source_revision,64) && hex(value.request_id)
    && hex(value.review_revision,64) && hex(value.github_revision); }
  function saved(cid) {
    try { const value = JSON.parse(sessionStorage.getItem(storageKey(cid)) || 'null');return value && validPayload(value.payload)
      && value.owner_key === account.owner && value.agent_id === account.agent && value.conversation_id === cid ? value : null; } catch { return null; }
  }
  function persist(record) { sessionStorage.setItem(storageKey(record.conversation_id),JSON.stringify(record)); }
  function receipt(value,id) {
    if (!value || value.id !== id || !['not_found','pending','completed','rejected','canceled','expired'].includes(value.status)
      || value.status === 'completed' && !hex(value.group_id)) throw new Error('The saved watch receipt could not be verified.');
    return {id,status:value.status,reason:String(value.reason || '').slice(0,100),group_id:hex(value.group_id) ? value.group_id : null,
      expires_epoch:integer(value.expires_epoch) ? value.expires_epoch : 0,created_epoch:integer(value.created_epoch) ? value.created_epoch : 0,
      completed_epoch:integer(value.completed_epoch) ? value.completed_epoch : 0};
  }
  function groupValue(value,cid = conversation()) {
    if (!value || !hex(value.id) || !hex(value.source_group_id) || !hex(value.source_revision,64) || !hex(value.request_id)
      || !positive(value.message_id) || value.owner_user_id !== Number(account.owner) || value.agent_id !== account.agent || value.conversation_id !== cid
      || typeof value.available !== 'boolean' || !integer(value.projection_version) || !hex(value.projection_revision,64)
      || !integer(value.count) || value.count > 10 || !Array.isArray(value.members) || value.members.length > 10) return null;
    if (value.members.some(member => !member || !hex(member.watch_id) || !/^S[1-9]\d?$/.test(member.source_label || '')
      || typeof member.removed !== 'boolean' || member.watch && (!hex(member.watch.id) || !hex(member.watch.revision)
        || member.watch.id !== member.watch_id || !['active','paused','stopped','blocked'].includes(member.watch.status)))
      || new Set(value.members.map(member => member.watch_id)).size !== value.members.length) return null;
    return value;
  }
  function reviewValue(value) {
    if (!value || typeof value.ready !== 'boolean') return null;
    if (!value.ready) return value;
    if (!hex(value.review_revision,64) || !hex(value.github_revision) || !Array.isArray(value.members) || !value.members.length || value.members.length > 10
      || value.members.some(member => !member || !positive(member.repository_id) || !positive(member.number) || typeof member.key !== 'string'
        || !/^S[1-9]\d?$/.test(member.source_label || '') || !['create','reuse'].includes(member.effect))
      || new Set(value.members.map(member => member.key)).size !== value.members.length) return null;
    return value;
  }
  function closeEditor() {
    if (!editor) return;const old = editor;editor = null;old.closed = true;old.read?.abort();clearInterval(old.timer);old.dialog.remove();
    if (scopeCurrent(old.cid) && old.returnFocus?.isConnected) old.returnFocus.focus({preventScroll:true});
  }
  function editorCurrent(value) { return editor === value && !value.closed && boundCurrent(value.bound); }
  function createEditor(source,bound) {
    closeEditor();const dialog = node('dialog',undefined,'vp3-gh-watch-dialog');dialog.dataset.githubWatchDialog = '';dialog.setAttribute('aria-labelledby','vp3GitHubWatchTitle');
    const header = node('header'),heading = node('h2','Review PR watches');heading.id = 'vp3GitHubWatchTitle';
    header.append(heading,button('Close','close',closeEditor));const status = node('p','','vp3-gh-watch-status');status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    const content = node('div',undefined,'vp3-gh-watch-content'),footer = node('footer');dialog.append(header,status,content,footer);document.body.append(dialog);
    const value = {dialog,status,content,footer,source,bound,cid:bound.conversationId,review:null,record:null,group:null,error:'',busy:'',closed:false,returnFocus:document.activeElement,read:null,timer:0};
    editor = value;dialog.addEventListener('cancel',event => { event.preventDefault();closeEditor(); });dialog.addEventListener('close',() => { if (editor === value) closeEditor(); });
    try { dialog.showModal(); } catch { closeEditor();return null; }
    value.timer = setInterval(() => { if (!editorCurrent(value)) closeEditor(); },200);return value;
  }
  async function loadReview(value) {
    if (!editorCurrent(value)) return;value.read?.abort();const controller = new AbortController();value.read = controller;value.review = null;value.record = null;value.group = null;value.error = '';value.busy = 'review';renderEditor(value);
    try {
      const data = await api('review',{source_group_id:value.source.id,source_revision:value.source.revision},value.cid,{signal:controller.signal});
      if (!editorCurrent(value) || value.read !== controller) return;
      value.review = reviewValue(data.review);if (!value.review) throw new Error('The exact watch selection could not be verified.');
    } catch (error) { if (editorCurrent(value) && value.read === controller && error.name !== 'AbortError') {
      if ([401,403,419].includes(Number(error.status))) withdrawGitHubDetails();value.error = errorText(error);
    } }
    finally { if (editorCurrent(value) && value.read === controller) { value.busy = '';value.read = null;renderEditor(value); } }
  }
  function openReview(source,bound) {
    if (!boundCurrent(bound) || !source || !hex(source.id) || !hex(source.revision,64) || source.available !== true
      || source.owner_user_id !== Number(account.owner) || source.agent_id !== account.agent || source.conversation_id !== bound.conversationId) return false;
    const value = createEditor({id:source.id,revision:source.revision},bound);if (!value) return false;
    const record = saved(value.cid);
    if (record && (!terminal(record.status) || record.payload.source_group_id === source.id && record.payload.source_revision === source.revision)) {
      value.record = record;renderEditor(value);void checkRequest(value);
    } else void loadReview(value);
    return true;
  }
  function renderEditor(value) {
    if (value.type === 'dependencies') { renderDependenciesEditor(value);return; }
    if (value.type === 'retry') { renderRetryEditor(value);return; }
    if (value.type === 'repair') { renderRepairEditor(value);return; }
    if (!editorCurrent(value)) return;value.content.replaceChildren();value.footer.replaceChildren();
    value.status.classList.toggle('vp3-gh-watch-error',Boolean(value.error));
    value.status.textContent = value.error || (value.busy === 'review' ? 'Checking the exact reviewed selection…' : value.busy === 'create' ? 'Saving the reviewed watch request…'
      : value.busy === 'cancel' ? 'Checking whether the unfinished request can be canceled…' : value.busy === 'request' ? 'Checking the saved request…' : '');
    if (value.record) {
      const status = value.record.status,confirmed = terminal(status);
      value.content.append(node('h3',status === 'completed' ? 'Watch request saved' : status === 'canceled' ? 'Unfinished request canceled'
        : status === 'expired' ? 'Watch request expired' : status === 'rejected' ? 'Watch request was not saved' : status === 'pending' ? 'Watch request received' : 'Watch request is unconfirmed'));
      value.content.append(node('p',status === 'completed' ? 'The original watch card is saved in this Chat. Existing paused or stopped watches keep their saved state.'
        : confirmed ? reasonText(value.record.receipt?.reason,status === 'canceled' ? 'No watches or card were created by this canceled request.' : 'Review the current selection before creating a new request.')
        : 'Keep this request while its result is checked. Retrying uses the same saved request and cannot create another card.'));
      if (status === 'pending' && positive(value.record.receipt?.expires_epoch)) value.content.append(node('p','Verification deadline: ' + date(value.record.receipt.expires_epoch),'vp3-gh-watch-muted'));
      if (status === 'completed' && value.group) {
        value.content.append(node('p',value.group.count + ' PRs in the original selection.'));
        const open = button('Show saved card','show-card',() => { const group = value.group;closeEditor();void showCard(group); });value.footer.append(open);
      }
      const check = button('Check saved request','check',() => { void checkRequest(value); });check.disabled = ['request','cancel'].includes(value.busy);value.footer.append(check);
      if (!confirmed) {
        if (status === 'not_found' && value.busy !== 'create') { const retry = button('Retry original request','retry',() => { void submit(value,value.record); });retry.disabled = Boolean(value.busy);value.footer.append(retry); }
        const cancel = button('Cancel unfinished request','cancel',() => { void cancelRequest(value); });cancel.disabled = value.busy === 'cancel';value.footer.append(cancel);
      } else {
        const again = button(status === 'completed' ? 'Review another watch request' : 'Review selection again','review-again',() => { void loadReview(value); });again.disabled = Boolean(value.busy);value.footer.append(again);
      }
      return;
    }
    if (value.review) {
      if (!value.review.ready) value.content.append(node('p',reasonText(value.review.reason),'vp3-gh-watch-error'));
      else {
        value.content.append(node('p','Save this exact ordered selection as one card in this private Chat. Saved watches continue when the browser is closed.'));
        const list = node('ol',undefined,'vp3-gh-watch-review-list');
        for (const member of value.review.members) { const item = node('li');item.append(node('strong',member.source_label + ' · ' + member.title));
          item.append(node('p','#' + member.number + ' · ' + (member.effect === 'create' ? 'Create a new watch' : 'Use the existing ' + String(member.watch_status || 'saved') + ' watch')));
          if (member.frozen_head) item.append(node('p','Reviewed head: ' + String(member.frozen_head).slice(0,12),'vp3-gh-watch-muted'));list.append(item); }
        value.content.append(list,node('p','Shared pause/resume settings and previously reviewed call settings stay with each saved watch.','vp3-gh-watch-muted'));
        if (value.review.capacity) value.content.append(node('p',value.review.capacity.used + ' of ' + value.review.capacity.max + ' saved watches used · ' + value.review.capacity.required + ' new watches needed.','vp3-gh-watch-muted'));
        const save = button('Save reviewed watches','save',() => { void createRequest(value); });save.disabled = Boolean(value.busy);value.footer.append(save);
      }
    }
    if (!value.busy) value.footer.append(button('Check selection again','review',() => { void loadReview(value); }));
  }
  async function createRequest(value) {
    if (!editorCurrent(value) || value.busy || !value.review?.ready) return;
    const unresolved = saved(value.cid);if (unresolved && !terminal(unresolved.status)) { value.record = unresolved;renderEditor(value);return; }
    const bytes = crypto.getRandomValues(new Uint8Array(16)),requestId = [...bytes].map(byte => byte.toString(16).padStart(2,'0')).join('');
    const record = {...requestScope(value.cid),status:'not_found',payload:{source_group_id:value.source.id,source_revision:value.source.revision,request_id:requestId,
      review_revision:value.review.review_revision,github_revision:value.review.github_revision}};
    try { persist(record); } catch { value.error = 'Browser storage is unavailable. The watch request has not been sent.';renderEditor(value);return; }
    value.record = record;await submit(value,record);
  }
  function acceptReceipt(record,data) {
    const result = receipt(data.request,record.payload.request_id),latest = saved(record.conversation_id);
    if (!identity() || !latest || latest.payload.request_id !== record.payload.request_id) return null;
    if (terminal(latest.status) && !terminal(result.status)) return latest;
    const next = {...latest,status:result.status,receipt:result};persist(next);return next;
  }
  function applyResult(value,record,data) {
    const next = acceptReceipt(record,data);if (!next || !editorCurrent(value) || value.record?.payload.request_id !== record.payload.request_id) return;
    value.record = next;value.group = data.group ? groupValue(data.group,value.cid) : null;
    if (next.status === 'completed' && (!value.group || value.group.id !== next.receipt.group_id)) throw new Error('The saved receipt is confirmed, but its original card could not be refreshed. Check again.');
    if (value.group) versionFloor.set(value.group.id,Math.max(versionFloor.get(value.group.id) || 0,value.group.projection_version));
    if (value.group?.available === false && value.group.reason === 'access_changed') withdrawGitHubDetails();
    if (next.status === 'completed') { void runtime()?.syncConversation?.(value.cid)?.catch?.(() => {});window.dispatchEvent(new Event('vp3:github-watch-request-completed')); }
  }
  async function submit(value,record) {
    if (!editorCurrent(value) || terminal(record.status) || pendingMutations.has(record.payload.request_id)) return;
    value.busy = 'create';value.error = '';renderEditor(value);
    const promise = api('create',record.payload,record.conversation_id,{mutating:true});pendingMutations.set(record.payload.request_id,promise);
    try { const data = await promise;applyResult(value,record,data); }
    catch (error) { if (editorCurrent(value) && value.record?.payload.request_id === record.payload.request_id) value.error = errorText(error) + ' Check the original saved request before creating another.'; }
    finally { pendingMutations.delete(record.payload.request_id);if (editorCurrent(value) && value.busy === 'create') { value.busy = '';renderEditor(value); } }
  }
  async function checkRequest(value) {
    if (!editorCurrent(value) || !value.record || ['request','cancel'].includes(value.busy)) return;
    const record = value.record;value.busy = 'request';value.error = '';renderEditor(value);
    try { applyResult(value,record,await api('request',{request_id:record.payload.request_id},value.cid)); }
    catch (error) { if (editorCurrent(value)) { if ([401,403,419].includes(Number(error.status))) withdrawGitHubDetails();value.error = errorText(error); } }
    finally { if (editorCurrent(value) && value.busy === 'request') { value.busy = '';renderEditor(value); } }
  }
  async function cancelRequest(value) {
    if (!editorCurrent(value) || !value.record || terminal(value.record.status) || value.busy === 'cancel') return;
    const record = value.record;value.busy = 'cancel';value.error = '';renderEditor(value);
    try { applyResult(value,record,await api('cancel',{request_id:record.payload.request_id},value.cid,{mutating:true})); }
    catch (error) { if (editorCurrent(value)) value.error = errorText(error) + ' Cancellation is not confirmed. Check the saved request.'; }
    finally { if (editorCurrent(value) && value.busy === 'cancel') { value.busy = '';renderEditor(value); } }
  }
  function githubUrl(value) {
    try { const url = new URL(value);return url.protocol === 'https:' && url.hostname === 'github.com' && !url.port && !url.username && !url.password
      && !url.search && !url.hash && /^\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+\/pull\/[1-9]\d*$/.test(url.pathname) ? url.href : ''; } catch { return ''; }
  }
  const stateLabel = value => ({active:'Active watch',paused:'Paused watch',stopped:'Stopped watch',blocked:'Watch needs attention',passed:'Checks passed',failure:'Checks need attention',
    running:'Checks running',queued:'Checks queued',draft:'Draft PR',waiting:'Waiting for checks',pending:'Checks pending',changes_requested:'Changes requested',conflict:'Merge conflict',merged:'Merged',closed:'Closed',unknown:'Status not yet known'}[value] || 'Status not yet known');
  function renderCard(element,entry) {
    if (!scopeCurrent(entry.group.conversation_id)) return;
    const group = entry.group;let host = element.querySelector('[data-github-watch-card]');
    const expanded = new Set([...host?.querySelectorAll('details[open]') || []].map(item => item.dataset.watchId));
    const focused = host?.contains(document.activeElement) ? {watch:document.activeElement.closest('[data-watch-id]')?.dataset.watchId,action:document.activeElement.dataset.githubWatchAction,summary:document.activeElement.tagName === 'SUMMARY'} : null;
    if (!host) { host = node('section',undefined,'vp3-gh-watch-card');host.dataset.githubWatchCard = group.id;(element.querySelector('.message-body') || element).append(host); }
    // The release panel owns its pending request. Keep that node through an identical watch refresh.
    const previousRelease = host.querySelector('[data-github-release-group]');
    const keepRelease = group.available && !entry.stale && previousRelease?.dataset.githubReleaseGroup === group.id
      && previousRelease.dataset.agentId === String(group.agent_id) && previousRelease.dataset.conversationId === String(group.conversation_id)
      && host.dataset.projectionRevision === group.projection_revision;
    host.replaceChildren();host.dataset.projectionRevision = group.projection_revision;host.dataset.projectionVersion = String(group.projection_version);host.dataset.stale = String(entry.stale);
    const title = node('h3','Saved PR watches · ' + group.count + (group.count === 1 ? ' PR' : ' PRs'));host.append(title);
    if (!group.available) host.append(node('p','Private PR details are unavailable with current access. The original watch receipt is retained.','vp3-gh-watch-muted'));
    const health = node('p',entry.stale ? 'Monitoring could not be refreshed. These saved observations may be out of date.' : String(group.health?.message || 'Worker health has not been confirmed.'),'vp3-gh-watch-health');
    health.dataset.state = entry.stale ? 'unavailable' : group.health?.state || 'unavailable';host.append(health);
    if (positive(group.health?.last_tick_epoch)) host.append(node('p',(entry.stale ? 'Last observed worker check: ' : 'Last worker check: ') + date(group.health.last_tick_epoch),'vp3-gh-watch-muted'));
    if (group.delivery?.state !== 'current' || Number(group.delivery?.delivered_version || 0) < group.projection_version)
      host.append(node('p',reasonText(group.delivery?.reason,'The background update to this original card is pending.'),'vp3-gh-watch-muted'));
    const list = node('ol',undefined,'vp3-gh-watch-members');
    for (const member of group.members) {
      const item = node('li'),details = node('details');details.dataset.watchId = member.watch_id;details.open = expanded.has(member.watch_id);
      const watch = member.watch,record = group.available && watch?.access_current ? watch.record : null,snapshot = group.available ? member.snapshot : null;
      const label = snapshot?.title || record?.title || 'Private PR details unavailable';
      const summary = node('summary',member.source_label + ' · ' + label);details.append(summary);
      const status = member.removed ? 'Saved watch removed' : stateLabel(watch?.status);
      const state = node('p',status + (record ? ' · ' + stateLabel(record.state) : ''),'vp3-gh-watch-member-state');state.dataset.watchStatus = member.removed ? 'removed' : watch?.status || 'unavailable';
      item.append(details,state);
      if (snapshot?.repository) details.append(node('p',snapshot.repository,'vp3-gh-watch-muted'));
      if (record) details.append(node('p','Latest observed head: ' + String(record.head || '').slice(0,12) + '. Checks passed does not establish merge readiness.'));
      for (const run of record?.workflows || []) {
        const match = String(run.url || '').match(/\/actions\/runs\/([1-9]\d*)$/),runId = match ? Number(match[1]) : 0;
        const already = (member.retries || []).some(retry => retry.available && retry.proof?.run_id === runId && retry.proof?.source_attempt === run.attempt);
        if (run.state !== 'failure' || !positive(runId) || already || record.merged || record.closed) continue;
        const retry = button('Review retry · ' + String(run.name || 'Failed workflow'),'retry-review',() => { void openRetry(group,member,runId); });
        retry.disabled = entry.stale || watchBusy.has(member.watch_id) || watch?.status !== 'active' || !ready();details.append(retry);
      }
      for (const retry of member.retries || []) {
        if (!retry.available || !record) continue;
        const section = node('section',undefined,'vp3-gh-repair');section.dataset.githubRetry = retry.id;
        section.append(node('h4','Workflow retry'),node('p',String(retry.proof?.workflow_name || 'Workflow')),
          node('p',retryLabel(retry.state),'vp3-gh-watch-member-state'));
        section.append(node('p','Reviewed attempt: ' + retry.proof.source_attempt + (retry.observed_attempt ? ' · Later attempt observed: ' + retry.observed_attempt : ''),'vp3-gh-watch-muted'));
        if (retry.reason === 'initiator_unverified') section.append(node('p','A later attempt was observed. Who started it could not be verified.','vp3-gh-watch-muted'));
        if (['submitting','uncertain','submitted'].includes(retry.state)) section.append(node('p','The original request will not be sent again. The server watch checks for a later attempt.','vp3-gh-watch-muted'));
        const check = button('Check retry result','retry-status',() => { void checkRetry(group,member,retry); });
        check.disabled = entry.stale || watchBusy.has(member.watch_id) || !ready();section.append(check);details.append(section);
      }
      const investigation = record?.investigation;
      if (investigation?.head === record?.head && investigation?.summary) {
        details.append(node('h4','Failure investigation'),node('p',investigation.summary),node('p',investigation.next_step));
        details.append(node('p',(investigation.coverage === 'partial' ? 'Limited evidence. ' : 'Bounded evidence. ') + (investigation.raw_logs_read ? 'Job-log sample read; raw text is not retained. ' : 'Raw job logs unavailable. ') + 'Findings are provisional.','vp3-gh-watch-muted'));
        if (investigation.candidate_files?.length) details.append(node('p','Candidate changed files: ' + investigation.candidate_files.join(', ')));
        for (const job of investigation.jobs || []) {
          const base = githubUrl(record.url);
          if (base && positive(job.run_id) && positive(job.job_id)) {
            const action = node('a','View failed job ' + job.job_id,'vp3-gh-watch-link');action.href = base.replace(/\/pull\/\d+$/, '/actions/runs/' + job.run_id + '/job/' + job.job_id);action.target='_blank';action.rel='noopener noreferrer';details.append(action);
          }
        }
      }
      if (snapshot?.head) details.append(node('p','Reviewed snapshot head: ' + String(snapshot.head).slice(0,12) + '. The analysis snapshot stays unchanged.','vp3-gh-watch-muted'));
      if (watch) {
        details.append(node('p','Last successful check: ' + date(watch.last_success_epoch),'vp3-gh-watch-muted'));
        if (watch.status === 'active' && positive(watch.next_due_epoch)) details.append(node('p','Next scheduled check: ' + date(watch.next_due_epoch),'vp3-gh-watch-muted'));
        if (watch.health?.message) details.append(node('p',String(watch.health.message),'vp3-gh-watch-muted'));
      }
      const href = githubUrl(record?.url || snapshot?.url);
      if (href) { const link = node('a','Open PR on GitHub','vp3-gh-watch-link');link.href = href;link.target = '_blank';link.rel = 'noopener noreferrer';details.append(link); }
      if (record?.state === 'failure' && investigation?.head === record.head && (!member.repair || ['cancelled','superseded','resolved'].includes(member.repair.state))) {
        const repair = button('Review repair assignment','repair-review',() => { void openRepair(group,member,false); });
        repair.disabled = entry.stale || !ready();details.append(repair);
      }
      if (member.repair?.available && record) {
        const repair = member.repair,section = node('section',undefined,'vp3-gh-repair');section.dataset.githubRepair = repair.id;
        section.append(node('h4','Specialist repair'),node('p',repairLabel(repair.state),'vp3-gh-watch-member-state'));
        if (repair.reason) section.append(node('p',reasonText(repair.reason,'Review the repair status before continuing.'),'vp3-gh-watch-muted'));
        const candidate = repair.native_revision;
        if (candidate?.head_sha) section.append(node('p','Tested commit: ' + candidate.head_sha,'vp3-gh-watch-muted'));
        if (positive(repair.repair_number)) {
          const link = node('a','Open repair PR #' + repair.repair_number,'vp3-gh-watch-link');
          const original = githubUrl(record.url);if (original) { link.href = original.replace(/\/pull\/\d+$/, '/pull/' + repair.repair_number);link.target='_blank';link.rel='noopener noreferrer';section.append(link); }
          section.append(node('p',repair.state === 'resolved' ? 'The exact repair merge and a later passing source commit were observed.' : repair.repair_merged ? 'Repair merge observed. A later passing source commit is required to resolve this assignment.' : 'The server is monitoring the exact published repair PR.','vp3-gh-watch-muted'));
        }
        const actions = node('div',undefined,'vp3-gh-watch-actions');
        if (['awaiting_approval','approved','uncertain'].includes(repair.state) && (!repair.publication_approved || repair.state === 'uncertain'))
          actions.append(button('Review candidate publication','repair-publication-review',() => { void openRepair(group,member,true); }));
        if (['publishing','uncertain'].includes(repair.state))
          actions.append(button('Check publication result','repair-recover',() => { void repairAction(group,member,'repair_recover',{assignment_id:repair.id}); }));
        if (['queued','investigating','working','testing','awaiting_approval','approved','failed'].includes(repair.state))
          actions.append(button('Cancel repair','repair-cancel',() => { void repairAction(group,member,'repair_cancel',{assignment_id:repair.id,revision:repair.revision}); }));
        for (const control of actions.children) control.disabled = entry.stale || watchBusy.has(member.watch_id) || !ready();
        section.append(actions);details.append(section);
      }
      if (watch && !member.removed) {
        const controls = node('div',undefined,'vp3-gh-watch-actions');
        for (const [operation,text] of watch.status === 'active' ? [['pause','Pause shared watch'],['stop','Stop shared watch']]
          : watch.status === 'stopped' ? [['resume','Resume shared watch'],['remove','Remove saved watch']] : [['resume','Resume shared watch'],['stop','Stop shared watch']]) {
          const control = button(text,operation,() => { void controlWatch(group,member,operation); });control.disabled = entry.stale || watchBusy.has(member.watch_id) || !ready()
            || operation === 'resume' && !hex(group.github_revision);control.setAttribute('aria-label',text + ' for ' + member.source_label);controls.append(control);
        }
        details.append(controls);
      }
      list.append(item);
    }
    host.append(list,node('p','Controls affect the same saved watch in every Chat where it is attached.','vp3-gh-watch-muted'));
    const graph=group.dependencies;
    if(group.available && graph?.available && graph.saved){
      const section=node('section',undefined,'vp3-gh-repair');section.dataset.githubDependencies=group.id;
      section.append(node('h4','Reviewed dependencies and conflicts'));
      if(graph.reason==='plan_access_changed')section.append(node('p','GitHub access changed. Review the dependency relationships again.','vp3-gh-watch-error'));
      const nodes=new Map((graph.nodes||[]).map(value=>[value.watch_id,value])),order=node('ol',undefined,'vp3-gh-watch-review-list');
      for(const id of graph.order||[]){const item=nodes.get(id);if(!item)continue;const row=node('li');
        row.append(node('strong',item.label+' · '+item.title),node('p',dependencyLabel(item.status)));
        if(item.requires.length)row.append(node('p','Requires merged PRs: '+item.requires.map(required=>nodes.get(required)?.label||'Unavailable PR').join(', '),'vp3-gh-watch-muted'));
        order.append(row);
      }
      section.append(order,node('p',graph.meaning,'vp3-gh-watch-muted'));host.append(section);
    }else if(graph?.reason==='upgrade_required')host.append(node('p','Run Database Upgrade to enable PR dependencies and conflicts.','vp3-gh-watch-muted'));
    const actions = node('div',undefined,'vp3-gh-watch-actions');const refresh = button('Refresh watch card','refresh',() => { void refreshMounted(true); });refresh.disabled = !ready();actions.append(refresh);
    const dependencies=button('Review dependencies and conflicts','dependencies-review',()=>{void openDependencies(group);});dependencies.disabled=entry.stale||!graph?.available||!ready();actions.append(dependencies);
    const sources = button('View reviewed sources','sources',() => { void window.VP3ChatSources?.openSavedGroup?.(group.source_group_id,group.source_revision); });sources.disabled = !ready();actions.append(sources);
    if (workspace) { const link = node('a','Manage watches and calls','vp3-gh-watch-link');link.href = workspace;actions.append(link); }host.append(actions);
    if(keepRelease)host.append(previousRelease);
    else if(group.available&&!entry.stale){const release=node('section');release.dataset.githubReleaseGroup=group.id;release.dataset.agentId=String(group.agent_id);release.dataset.conversationId=String(group.conversation_id);const open=node('button','Release packages','vp3-gh-watch-button');open.type='button';open.dataset.githubReleaseOpen='';open.setAttribute('aria-expanded','false');release.append(open);host.append(release);}
    if (entry.error) { const error = node('p',entry.error,'vp3-gh-watch-error');error.setAttribute('role','status');host.append(error); }
    if (focused) { const section = focused.watch ? [...host.querySelectorAll('[data-watch-id]')].find(item => item.dataset.watchId === focused.watch) : host;
      const target = focused.summary ? section?.querySelector('summary') : [...section?.querySelectorAll('[data-github-watch-action]') || []].find(item => item.dataset.githubWatchAction === focused.action);
      if (target && !target.disabled) target.focus({preventScroll:true}); }
  }
  function bindMessage(element,value) {
    if (!element) return;const cid = Number(element.dataset.chatConversationId),group = groupValue(value,cid),previous = mounted.get(element);
    if (!group || !scopeCurrent(cid) || Number(element.dataset.chatMessageId) !== group.message_id || element.dataset.chatMessageRole !== 'assistant') {
      element.querySelector('[data-github-watch-card]')?.remove();mounted.delete(element);element._vp3ChatGitHubWatches = null;return;
    }
    const floor = Math.max(versionFloor.get(group.id) || 0,previous?.group.projection_version || 0);
    if (group.available && group.projection_version < floor) return;
    if (!group.available && group.reason === 'access_changed') withdrawGitHubDetails();
    versionFloor.set(group.id,Math.max(floor,group.projection_version));element.dataset.chatGitHubWatchGroupId = group.id;element._vp3ChatGitHubWatches = group;
    const entry = {group,stale:group.members.some(member => watchBusy.has(member.watch_id)),error:'',confirmed:Date.now()};mounted.set(element,entry);renderCard(element,entry);
  }
  function markStale(ids,error = '') {
    for (const [element,entry] of mounted) if (ids.includes(Number(element.dataset.chatMessageId))) { entry.stale = true;entry.error = error;renderCard(element,entry); }
  }
  async function refreshMounted(force = false) {
    if (refreshing) { if (force) refreshAgain = true;return; }
    if (!ready() || document.hidden || navigator.onLine === false || !force && Date.now() - lastRefresh < 15000) return;
    const cid = conversation(),revision = epoch,all = [...thread.querySelectorAll('[data-chat-git-hub-watch-group-id][data-chat-message-role="assistant"]')]
      .filter(element => Number(element.dataset.chatConversationId) === cid).map(element => Number(element.dataset.chatMessageId)).filter(positive);
    if (!all.length || typeof runtime()?.refreshGitHubWatches !== 'function') return;
    const count = Math.min(24,all.length),ids = Array.from({length:count},(_,index) => all[(refreshCursor + index) % all.length]);refreshCursor = (refreshCursor + count) % all.length;
    refreshing = true;lastRefresh = Date.now();const before = Date.now();
    try {
      const result = await runtime().refreshGitHubWatches(cid,ids);
      if (revision !== epoch || !scopeCurrent(cid)) return;
      if (result === false) return;
      const missing = ids.filter(id => ![...mounted].some(([element,entry]) => Number(element.dataset.chatMessageId) === id && entry.confirmed >= before));
      if (missing.length) markStale(missing);
    } catch (error) {
      if (revision !== epoch || !scopeCurrent(cid)) return;
      if ([401,403,419].includes(Number(error.status))) clearPrivateCards();else markStale(ids);
    } finally { refreshing = false;if (refreshAgain) { refreshAgain = false;void refreshMounted(true); } }
  }
  async function controlWatch(group,member,operation) {
    if (!ready(group.conversation_id) || watchBusy.has(member.watch_id) || !member.watch) return;
    const cid = group.conversation_id,revision = epoch;watchBusy.add(member.watch_id);
    const affected = () => [...mounted].filter(([,entry]) => entry.group.members.some(item => item.watch_id === member.watch_id));
    for (const [element,entry] of affected()) { entry.stale = true;entry.error = '';renderCard(element,entry); }
    let error = '';
    try {
      const data = await api('control',{group_id:group.id,watch_id:member.watch_id,watch_revision:member.watch.revision,operation,
        ...(operation === 'resume' ? {github_revision:group.github_revision} : {})},cid,{mutating:true});
      if (revision !== epoch || !scopeCurrent(cid)) return;
      const current = groupValue(data.group,cid);if (!current || current.id !== group.id) throw new Error('The changed watch could not be matched to its original card.');
      if (!current.available && current.reason === 'access_changed') withdrawGitHubDetails();
      // A group's version includes all of its members. An unrelated member can
      // advance this card beyond a sibling that shares only the changed watch.
      versionFloor.set(current.id,Math.max(versionFloor.get(current.id) || 0,current.projection_version));
      // Sibling cards reconcile using their own versions; discard any history
      // read started before this control completed so it cannot restore old state.
      runtime()?.invalidateGitHubWatchRefresh?.();
    } catch (failure) { if (revision === epoch && scopeCurrent(cid)) {
      if ([401,403,419].includes(Number(failure.status))) withdrawGitHubDetails();error = errorText(failure) + ' Saved state is being checked before another change.';
    } }
    finally {
      watchBusy.delete(member.watch_id);
      if (revision === epoch && scopeCurrent(cid)) { for (const [element,entry] of affected()) { entry.stale = true;entry.error = error;renderCard(element,entry); }
        await refreshMounted(true); }
    }
  }
  async function showCard(group) {
    if (!scopeCurrent(group.conversation_id)) return;
    try { await runtime()?.syncConversation?.(group.conversation_id);if (!scopeCurrent(group.conversation_id)) return;
      const element = thread.querySelector('[data-chat-message-id="' + group.message_id + '"]');
      if (element) element.scrollIntoView({block:'nearest',behavior:'smooth'});else notice('The original saved card is unavailable here. No replacement card was created.');
    } catch { notice('The original saved card could not be refreshed. Check again.'); }
  }
  const repairLabel = state => ({queued:'Queued for OB1 and Coding',investigating:'Investigating the assigned failure',working:'Preparing repair',testing:'Testing repair',
    awaiting_approval:'Candidate ready for review',approved:'Candidate approved',publishing:'Publishing the approved candidate',published:'Monitoring repair PR',
    uncertain:'Publication result needs checking',failed:'Repair run needs attention',blocked:'Repair blocked',superseded:'Source changed; assignment superseded',
    cancelled:'Repair canceled',resolved:'Repair verified and resolved'}[state] || 'Repair status unavailable');
  const dependencyLabel=state=>({merged:'Merge observed',closed:'Closed without merge',conflict:'GitHub reports a conflict',draft:'Draft PR',changes_requested:'Review changes requested',
    failure:'Checks failed',pending:'Checks pending',observed_clear:'Checks clear; GitHub reports no conflict',waiting_dependencies:'Waiting for required PR merges',
    review_changed:'Source or access changed; review dependencies again',merged_dependencies_unverified:'Merge observed; required merges unverified',unverified:'Current source or conflict status unverified'}[state]||'Status unverified');
  async function openDependencies(group){
    const cid=group.conversation_id,captured=epoch;if(!ready(cid)||!group.dependencies?.available)return;
    const bound={ownerKey:account.owner,agentId:account.agent,conversationId:cid,isCurrent:()=>captured===epoch&&scopeCurrent(cid)},value=createEditor(null,bound);if(!value)return;
    value.type='dependencies';value.group=group;value.edges=(group.dependencies.edges||[]).map(edge=>({...edge}));value.nodes=group.dependencies.nodes||[];
    value.dialog.querySelector('h2').textContent='Review dependencies and conflicts';await reviewDependencies(value);
  }
  async function reviewDependencies(value){
    if(!editorCurrent(value)||value.busy)return;value.busy='review';value.error='';value.review=null;renderDependenciesEditor(value);
    try{
      const data=await api('dependencies_review',{group_id:value.group.id,edges:value.edges},value.cid);
      if(!editorCurrent(value))return;const review=data.review;
      if(review?.ready!==true||!hex(review.review_revision,64)||!hex(review.plan_revision)||!Array.isArray(review.nodes))throw new Error('The exact PR dependency review could not be verified.');
      value.review=review;value.nodes=review.nodes;value.edges=review.edges.map(edge=>({...edge}));
    }catch(error){if(editorCurrent(value)){if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();else value.error=errorText(error);}}
    finally{if(editorCurrent(value)){value.busy='';renderDependenciesEditor(value);}}
  }
  function renderDependenciesEditor(value){
    if(!editorCurrent(value))return;value.content.replaceChildren();value.footer.replaceChildren();value.status.textContent=value.error||(value.busy?'Checking the reviewed dependency plan…':'');
    const lookup=new Map(value.nodes.map(item=>[item.watch_id,item]));
    value.content.append(node('p','Choose which PRs must merge before another PR in this saved selection. Saving changes only this private plan.'));
    const statuses=node('ul');for(const item of value.nodes)statuses.append(node('li',item.label+' · '+item.title+' · '+dependencyLabel(item.status)));value.content.append(statuses);
    const select=(label)=>{const wrap=node('label',label,'vp3-gh-dependency-field'),field=node('select');field.setAttribute('aria-label',label);field.disabled=Boolean(value.busy);
      for(const item of value.nodes){const option=node('option',item.label+' · '+item.title);option.value=item.watch_id;field.append(option);}wrap.append(field);return {wrap,field};};
    const dependent=select('PR needing dependency'),required=select('Required PR');if(value.nodes.length>1)required.field.value=value.nodes[1].watch_id;
    const add=button('Add dependency','dependencies-add',()=>{
      if(value.busy)return;value.error='';const edge={dependent:dependent.field.value,requires:required.field.value};
      if(edge.dependent===edge.requires){value.error='Choose two different PRs.';renderDependenciesEditor(value);return;}
      if(value.edges.some(item=>item.dependent===edge.dependent&&item.requires===edge.requires)){value.error='That dependency is already selected.';renderDependenciesEditor(value);return;}
      value.edges.push(edge);value.review=null;renderDependenciesEditor(value);
    });add.disabled=Boolean(value.busy)||value.nodes.length<2||value.edges.length>=20;value.content.append(dependent.wrap,required.wrap,add);
    const edges=node('ul',undefined,'vp3-gh-watch-review-list');
    for(const [index,edge] of value.edges.entries()){
      const row=node('li');row.append(node('span',(lookup.get(edge.dependent)?.label||'Unavailable PR')+' requires '+(lookup.get(edge.requires)?.label||'Unavailable PR')+' to merge first.'));
      const remove=button('Remove dependency','dependencies-remove',()=>{if(value.busy)return;value.edges.splice(index,1);value.review=null;value.error='';renderDependenciesEditor(value);});remove.disabled=Boolean(value.busy);row.append(remove);edges.append(row);
    }value.content.append(edges);
    if(value.review?.suggestions?.length){const suggested=button('Use suggested stacked-PR links','dependencies-suggest',()=>{if(value.busy)return;value.edges=value.review.suggestions.map(edge=>({...edge}));value.review=null;renderDependenciesEditor(value);});suggested.disabled=Boolean(value.busy);value.content.append(suggested,node('p','Suggestions match a selected PR base branch and commit to another selected PR head. Review the relationships before saving.','vp3-gh-watch-muted'));}
    value.content.append(node('p',value.review?.meaning||'A dependency merge does not prove code compatibility. This plan grants no merge authority.','vp3-gh-watch-muted'));
    const review=button('Review updated dependencies','dependencies-refresh',()=>{void reviewDependencies(value);});review.disabled=Boolean(value.busy);value.footer.append(review);
    const save=button('Save reviewed dependencies','dependencies-save',()=>{void saveDependencies(value);});save.disabled=Boolean(value.busy)||!value.review?.ready;value.footer.append(save);
  }
  async function saveDependencies(value){
    if(!editorCurrent(value)||value.busy||!value.review?.ready)return;const cid=value.cid,captured=epoch;value.busy='save';value.error='';renderDependenciesEditor(value);
    try{
      await api('dependencies_save',{group_id:value.group.id,edges:value.review.edges,plan_revision:value.review.plan_revision,review_revision:value.review.review_revision},cid,{mutating:true});
      if(editorCurrent(value))closeEditor();
    }catch(error){if(editorCurrent(value)){if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();else value.error=errorText(error)+' Refresh the original card to check the saved plan.';}}
    finally{if(editorCurrent(value)){value.busy='';renderDependenciesEditor(value);}if(captured===epoch&&scopeCurrent(cid))await refreshMounted(true);}
  }
  const retryLabel = state => ({submitting:'Retry submission needs checking',submitted:'Retry accepted; waiting for a later attempt',uncertain:'Retry response unconfirmed',
    queued:'Retried workflow queued',running:'Retried workflow running',passed:'Retried workflow passed',failed:'Retried workflow failed; another attempt needs a new review',
    cancelled:'Retried workflow canceled',rejected:'GitHub rejected the retry',blocked:'Retry blocked',superseded:'Source or attempt changed; retry superseded'}[state] || 'Retry status unavailable');
  async function openRetry(group,member,runId) {
    const cid=group.conversation_id,captured=epoch;if(!ready(cid))return;
    const bound={ownerKey:account.owner,agentId:account.agent,conversationId:cid,isCurrent:()=>captured===epoch&&scopeCurrent(cid)};
    const value=createEditor(null,bound);if(!value)return;
    value.type='retry';value.group=group;value.member=member;value.runId=runId;value.busy='review';
    value.dialog.querySelector('h2').textContent='Review failed-job retry';renderRetryEditor(value);
    try{
      const data=await api('retry_review',{watch_id:member.watch_id,run_id:runId},cid);
      if(!editorCurrent(value))return;
      const review=data.review;
      if(review?.ready!==true || !hex(review.review_revision,64) || !positive(review.review_epoch) || review.proof?.run_id!==runId
        || !Array.isArray(review.proof.failed_jobs) || !review.proof.failed_jobs.length)throw new Error('The exact failed-job retry review could not be verified.');
      value.review=review;
    }catch(error){if(editorCurrent(value)){if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();value.error=errorText(error);}}
    finally{if(editorCurrent(value)){value.busy='';renderRetryEditor(value);}}
  }
  function renderRetryEditor(value) {
    if(!editorCurrent(value))return;value.content.replaceChildren();value.footer.replaceChildren();
    value.status.textContent=value.error || (value.busy?'Checking the exact failed-job retry…':'');
    const review=value.review;if(!review)return;const proof=review.proof;
    value.content.append(node('p',proof.repository+' · PR #'+proof.pr_number),node('h3',proof.workflow_name),
      node('p','PR head: '+proof.head_sha),node('p','PR base: '+proof.base_sha),node('p','Workflow run '+proof.run_id+' · Attempt '+proof.source_attempt));
    const jobs=node('ul');for(const job of proof.failed_jobs)jobs.append(node('li','Failed job '+job.id+' · '+job.conclusion));
    value.content.append(jobs,node('p',review.effect),node('p','Review expires: '+date(review.expires_epoch),'vp3-gh-watch-muted'));
    if(!value.sent){const approve=button('Approve retry of failed jobs','retry-approve',()=>{void approveRetry(value);});approve.disabled=Boolean(value.busy)||Date.now()>review.expires_epoch*1000;value.footer.append(approve);}
    if(value.sent)value.content.append(node('p','The saved retry result is being followed in the original Chat card. Close this review and refresh that card.'));
  }
  async function approveRetry(value) {
    if(!editorCurrent(value)||value.busy||value.sent||!value.review)return;
    const cid=value.cid,revision=epoch,watchId=value.member.watch_id;value.busy='approve';value.sent=true;watchBusy.add(watchId);renderRetryEditor(value);
    try{
      await api('retry_approve',{watch_id:watchId,run_id:value.runId,review_epoch:value.review.review_epoch,review_revision:value.review.review_revision},cid,{mutating:true});
      if(editorCurrent(value))closeEditor();
    }catch(error){if(editorCurrent(value)){if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();else value.error=errorText(error)+' Check the original watch card; the retry will not be automatically sent again.';}}
    finally{watchBusy.delete(watchId);if(editorCurrent(value)){value.busy='';renderRetryEditor(value);}if(revision===epoch&&scopeCurrent(cid))await refreshMounted(true);}
  }
  async function checkRetry(group,member,retry) {
    const cid=group.conversation_id,revision=epoch;if(!ready(cid)||watchBusy.has(member.watch_id))return;watchBusy.add(member.watch_id);
    try{await api('retry_status',{retry_id:retry.id},cid);}
    catch(error){if(revision===epoch&&scopeCurrent(cid)){if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();else notice(errorText(error));}}
    finally{watchBusy.delete(member.watch_id);if(revision===epoch&&scopeCurrent(cid))await refreshMounted(true);}
  }
  async function openRepair(group,member,publication) {
    const cid=group.conversation_id,captured=epoch;
    if (!ready(cid)) return;
    const bound={ownerKey:account.owner,agentId:account.agent,conversationId:cid,isCurrent:()=>captured===epoch&&scopeCurrent(cid)};
    const value=createEditor(null,bound);if(!value)return;
    value.type='repair';value.member=member;value.publication=publication;value.dialog.querySelector('h2').textContent=publication?'Review candidate publication':'Review repair assignment';
    value.busy='review';renderRepairEditor(value);
    try {
      const data=await api(publication?'repair_publication_review':'repair_review',publication?{assignment_id:member.repair.id}:{watch_id:member.watch_id},cid);
      if (!editorCurrent(value)) return;
      if (!data.review || typeof data.review.ready!=='boolean' || !hex(data.review.review_revision,64)) throw new Error('The repair review could not be verified.');
      value.review=data.review;
    } catch(error) { if(editorCurrent(value))value.error=errorText(error); }
    finally { if(editorCurrent(value)){value.busy='';renderRepairEditor(value);} }
  }
  function renderRepairEditor(value) {
    if(!editorCurrent(value))return;value.content.replaceChildren();value.footer.replaceChildren();
    value.status.textContent=value.error || (value.busy?'Checking the current repair…':'');
    const review=value.review;if(!review)return;
    const evidence=review.evidence || review.assignment?.evidence,candidate=review.assignment?.native_revision;
    if(evidence){
      value.content.append(node('p',evidence.finding),node('p','Assigned head: ' + evidence.head_sha),node('p','Source base: ' + evidence.base_sha));
      const missing=node('ul');for(const text of evidence.missing_evidence || [])missing.append(node('li',text));value.content.append(missing);
      value.content.append(node('p',evidence.recommended_approach));
    }
    if(candidate){
      value.content.append(node('h3','Exact tested candidate'),node('p',candidate.head_sha),node('p',candidate.summary));
      const checks=node('ul');for(const text of candidate.checks || [])checks.append(node('li',text));value.content.append(checks);
      try { const preview=new URL(candidate.preview_url);if(preview.protocol==='https:'&&!preview.username&&!preview.password){
        const link=node('a','Open verified preview','vp3-gh-watch-link');link.href=preview.href;link.target='_blank';link.rel='noopener noreferrer';value.content.append(link);
      }} catch {}
    }
    value.content.append(node('p',value.publication?review.effect:'Assign this failure through OB1 to Coding using the existing private Development queue. Review and publication are separate steps.'));
    if(!review.ready)value.content.append(node('p',reasonText(review.reason,{enable_code_and_stage:'Enable Code and Stage in Development before assigning repairs.',runner_unavailable:'Configure the isolated Development runner before assigning repairs.',publication_not_configured:'Configure the reviewed publisher before approving publication.',candidate_not_available:'The exact staged candidate is unavailable or expired.'}[review.reason])));
    const approve=button(value.publication?'Approve this commit for draft PR':'Assign reviewed repair',value.publication?'repair-publish':'repair-assign',async()=>{
      if(!editorCurrent(value)||value.busy||!review.ready)return;value.busy='saving';renderRepairEditor(value);
      try {
        await api(value.publication?'repair_publish':'repair_assign',value.publication?{assignment_id:value.member.repair.id,review_revision:review.review_revision}
          :{watch_id:value.member.watch_id,review_revision:review.review_revision},value.cid,{mutating:true});
        if(editorCurrent(value)){closeEditor();await refreshMounted(true);}
      } catch(error) { if(editorCurrent(value)){value.error=errorText(error)+' Refresh the original card to check the saved result.';value.review=null;} }
      finally { if(editorCurrent(value)){value.busy='';renderRepairEditor(value);} }
    });approve.disabled=!review.ready||Boolean(value.busy);value.footer.append(approve);
  }
  async function repairAction(group,member,action,fields) {
    if(!ready(group.conversation_id)||watchBusy.has(member.watch_id))return;
    const captured=epoch;watchBusy.add(member.watch_id);
    for(const [element,entry] of mounted)renderCard(element,entry);
    try { const data=await api(action,fields,group.conversation_id,{mutating:true});
      if(captured===epoch&&scopeCurrent(group.conversation_id)&&data.confirmed===false)notice('No repair PR has been confirmed. Check the saved publication before approving another attempt.');
    } catch(error) { if(captured===epoch&&scopeCurrent(group.conversation_id)){
      if([401,403,419].includes(Number(error.status)))withdrawGitHubDetails();notice(errorText(error));
    }} finally {watchBusy.delete(member.watch_id);if(captured===epoch&&scopeCurrent(group.conversation_id))await refreshMounted(true);}
  }
  function withdrawGitHubDetails(broadcast = true) {
    authorityGeneration++;runtime()?.invalidateGitHubWatchRefresh?.();
    if (['repair','retry','dependencies'].includes(editor?.type)) closeEditor();
    if (editor) { editor.review = null;editor.read?.abort();if (editor.group?.available) editor.group = null;
      editor.error = reasonText('access_changed');if (editorCurrent(editor)) renderEditor(editor);else closeEditor(); }
    for (const [element,entry] of mounted) {
      const members = entry.group.members.map(member => {
        const watch = member.watch ? {...member.watch,access_current:false,record:null} : null;
        if (watch) { delete watch.repository_id;delete watch.repository;delete watch.number; }
        return {...member,key:'',snapshot:null,watch,repair:null,retries:[]};
      });
      entry.group = {...entry.group,available:false,reason:'access_changed',github_revision:null,members,dependencies:{available:false,reason:'access_changed'}};entry.stale = true;
      element._vp3ChatGitHubWatches = entry.group;renderCard(element,entry);
    }
    if (broadcast) window.dispatchEvent(new CustomEvent('vp3:github-access-changed',{detail:{origin:'watches'}}));
  }
  function clearPrivateCards() {
    epoch++;closeEditor();for (const controller of reads) controller.abort();
    for (const [element] of mounted) { element.querySelector('[data-github-watch-card]')?.remove();element._vp3ChatGitHubWatches = null; }
    mounted.clear();versionFloor.clear();lastRefresh = 0;
  }
  for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context','pagehide']) window.addEventListener(event,clearPrivateCards);
  window.addEventListener('vp3:github-access-changed',event => { if (event.detail?.origin !== 'watches') withdrawGitHubDetails(false); });
  for (const event of ['vp3:chat-context-ready','vp3:chat-history-updated','online','pageshow']) window.addEventListener(event,() => { void refreshMounted(); });
  document.addEventListener('visibilitychange',() => { if (!document.hidden) void refreshMounted(true); });
  setInterval(() => { for (const [element] of mounted) if (!element.isConnected) mounted.delete(element);void refreshMounted(); },15000);
  window.VP3ChatGitHubWatches = Object.freeze({version:1,openReview,bindMessage,refresh:() => refreshMounted(true)});
  for (const element of thread.querySelectorAll('[data-chat-message-id]')) if (element._vp3ChatGitHubWatches) bindMessage(element,element._vp3ChatGitHubWatches);
})();
