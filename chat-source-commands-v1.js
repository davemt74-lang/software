(() => {
  'use strict';
  if (window.VP3ChatSources?.version === 1) return;
  const cfg = window.VP3_CHAT_SOURCES_V1;
  const form = document.getElementById('chatForm'), input = document.getElementById('chatInput');
  const shell = document.getElementById('chatComposerShell'), thread = document.getElementById('chatThread');
  if (!cfg || !form || !input || !shell || !thread) return;
  const account = Object.freeze({owner:String(cfg.ownerKey || ''), agent:Number(cfg.agentId || 0),
    csrf:String(cfg.csrf || ''), binding:String(cfg.workingAttentionBinding || ''), endpoint:String(cfg.endpoint || '')});
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const groupId = value => typeof value === 'string' && /^[a-f0-9]{32}$/.test(value);
  const revisionId = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
  const runtime = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const conversation = () => Number(runtime()?.conversationId?.() || 0);
  const maxSources = 10;
  let active = null, selected = null, restoring = null, generation = 0, reserveFrame = 0, githubAuthority = 0;
  const destination = (() => { const params = new URLSearchParams(location.search), id = params.get('source_group'), label = params.get('source');
    return params.getAll('source_group').length === 1 && groupId(id) && (!label || params.getAll('source').length === 1 && /^S[1-9]\d?$/.test(label))
      ? {id,label:label || '',opened:false,pending:false} : null; })();
  const requests = new Set();
  const node = (tag, text, cls) => { const element = document.createElement(tag); if (text !== undefined) element.textContent = text;
    if (cls) element.className = cls; return element; };
  const button = (text, action) => { const element = node('button', text, 'vp3-source-button'); element.type = 'button';
    if (action) element.dataset.sourceAction = action; return element; };
  function endpoint(value) {
    try { const url = new URL(value, location.href); return url.origin === location.origin && /^https?:$/.test(url.protocol)
      && !url.username && !url.password && !url.hash && !url.search && url.pathname.endsWith('/api/chat-sources-v1.php') ? url.href : ''; }
    catch { return ''; }
  }
  const address = endpoint(account.endpoint);
  if (!address || !account.owner || !account.csrf || !account.binding) return;
  const chatPath = new URL('../chat.php', address).pathname;
  function identity() {
    const live = window.STONEFELLOW_CHAT, current = window.VP3_CHAT_SOURCES_V1;
    return Boolean(current && live && String(live.userId) === account.owner && Number(live.agentId || 0) === account.agent
      && String(live.csrf || '') === account.csrf && String(live.workingAttentionBinding || '') === account.binding
      && String(current.ownerKey) === account.owner && Number(current.agentId || 0) === account.agent
      && String(current.endpoint) === account.endpoint && String(current.csrf) === account.csrf
      && String(current.workingAttentionBinding) === account.binding);
  }
  function privateScope(cid = conversation()) {
    return identity() && positive(cid) && cid === conversation() && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function ready() {
    const chat = runtime();
    return privateScope() && chat?.isReady?.() && !input.disabled && !chat.isBusy?.() && !chat.isRestoring?.()
      && !chat.hasInitiativeReply?.() && thread.dataset.view === 'chat';
  }
  function boundCurrent(bound) {
    if (!ready() || !bound || String(bound.ownerKey) !== account.owner || bound.agentId !== account.agent
      || bound.conversationId !== conversation() || typeof bound.isCurrent !== 'function') return false;
    try { return bound.isCurrent() === true; } catch { return false; }
  }
  function scoped(value, cid = conversation()) {
    return value && value.owner_user_id === Number(account.owner) && value.agent_id === account.agent
      && value.conversation_id === cid && privateScope(cid);
  }
  function safeUrl(value) {
    if (typeof value !== 'string') return '';
    try { const url = new URL(value, location.href); return url.origin === location.origin && !url.username && !url.password
      && !url.hash && url.pathname === chatPath && [...url.searchParams.keys()].every(key =>
        ['agent','agent_id','conversation_id','source_group','source','message_id','capture_id','annotation','specialist'].includes(key))
        && (!url.searchParams.has('specialist') || url.searchParams.get('specialist') === 'annotation') ? url.href : ''; }
    catch { return ''; }
  }
  function safeRef(ref) { return typeof ref === 'string' && ref.length >= 16 && ref.length <= 12000 && !/[\s\u0000-\u001f]/.test(ref); }
  function sourceValue(value, index) {
    if (!value || !['email','emails','capture','gmail_capture','browser_capture','note','github_pr'].includes(value.kind)
      || !safeRef(value.ref) || typeof value.key !== 'string' || value.key.length > 300) return null;
    const source = {...value, label:typeof value.label === 'string' && /^S[1-9]\d?$/.test(value.label) ? value.label : 'S' + (index + 1),
      title:String(value.title || 'Untitled source').slice(0,400), from:String(value.from || '').slice(0,400),
      text:String(value.text || '').slice(0,120000), note:String(value.note || '').slice(0,12000),
      snippet:String(value.snippet || '').slice(0,1200), coverage:String(value.coverage || 'full'),
      coverage_detail:String(value.coverage_detail || '').slice(0,1000), attachments:Array.isArray(value.attachments) ? value.attachments.slice(0,40) : []};
    source.view_url = safeUrl(value.view_url);
    return source;
  }
  function publicGroup(value, cid = conversation()) {
    if (!scoped(value, cid) || !groupId(value.id) || typeof value.available !== 'boolean') return null;
    if (!value.available) return {...value, sources:[], count:0};
    if (!revisionId(value.revision)) return null;
    if (!Array.isArray(value.sources) || !value.sources.length || value.sources.length > maxSources) return null;
    const sources = value.sources.map(sourceValue);
    if (sources.some(source => !source) || new Set(sources.map(source => source.key)).size !== sources.length
      || new Set(sources.map(source => source.label)).size !== sources.length || value.count !== sources.length) return null;
    return {...value,sources};
  }
  function key(cid) { return 'vp3:chat-sources:' + account.owner + ':' + account.agent + ':' + cid; }
  function saved(cid) { try { return JSON.parse(sessionStorage.getItem(key(cid)) || 'null'); } catch { return null; } }
  function save(value, cid = conversation()) { try { sessionStorage.setItem(key(cid), JSON.stringify({binding:account.binding,...value})); } catch {} }
  function remember() {
    if (!selected || !privateScope(selected.conversationId)) return;
    save({group_id:selected.group.id,revision:selected.group.revision,request_id:selected.requestId || '',
      request_text:selected.requestText || '',unconfirmed:selected.unconfirmed === true,used:selected.used === true,
      label_review_text:selected.labelReviewText || ''}, selected.conversationId);
  }
  function notice(message) { runtime()?.showTurnNotice?.(message); }
  function errorText(error) { return typeof error?.message === 'string' ? error.message.slice(0,500) : 'The selected sources could not be read. Try again.'; }
  async function api(action, fields, current, signal) {
    const cid = conversation(), githubAtRequest = githubAuthority, controller = new AbortController(); requests.add(controller);
    const abort = () => controller.abort(); signal?.addEventListener('abort', abort, {once:true});
    const timer = setTimeout(abort,45000);
    try {
      if (!current() || signal?.aborted) throw new DOMException('Chat changed.','AbortError');
      const response = await fetch(address,{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':account.binding},
        body:JSON.stringify({action,owner_key:account.owner,agent_id:account.agent,conversation_id:cid,csrf_token:account.csrf,...fields}),signal:controller.signal});
      const data = await response.json().catch(() => null);
      if (!current() || cid !== conversation()) throw new DOMException('Chat changed.','AbortError');
      if (githubAtRequest !== githubAuthority && (action === 'github_repositories' || fields.kind === 'github'
        || data?.source?.kind === 'github_pr' || data?.group?.sources?.some(source => source.kind === 'github_pr')
        || data?.items?.some(source => source.kind === 'github_pr'))) throw new DOMException('GitHub access changed.','AbortError');
      if (!response.ok || data?.ok !== true) { const error = new Error(data?.error || 'Sources are temporarily unavailable. Try again.'); error.status = response.status; throw error; }
      if (data.owner_key !== account.owner || data.agent_id !== account.agent || data.conversation_id !== cid)
        throw new Error('The source response could not be matched to this Chat.');
      return data;
    } finally { clearTimeout(timer); signal?.removeEventListener('abort',abort); requests.delete(controller); }
  }
  const strip = node('section',undefined,'vp3-source-strip'); strip.hidden = true; strip.dataset.chatSources = '';
  strip.setAttribute('aria-label','Sources for your Agent request'); form.before(strip);
  function reserveSpace() {
    if (reserveFrame) return;
    reserveFrame = requestAnimationFrame(() => { reserveFrame = 0;
      const overlap = !strip.hidden && shell.isConnected ? Math.max(0,thread.getBoundingClientRect().bottom - shell.getBoundingClientRect().top) : 0;
      if (overlap > 1) { thread.style.setProperty('--vp3-source-composer-space',Math.ceil(overlap + 16) + 'px'); thread.dataset.vp3SourceComposerSpace = ''; }
      else { thread.style.removeProperty('--vp3-source-composer-space'); delete thread.dataset.vp3SourceComposerSpace; }
    });
  }
  if (typeof ResizeObserver === 'function') new ResizeObserver(reserveSpace).observe(shell);
  if (typeof MutationObserver === 'function') new MutationObserver(() => renderStrip()).observe(input,{attributes:true,attributeFilter:['disabled']});
  window.addEventListener('resize',reserveSpace,{passive:true});
  function summary(sources) {
    const emails = sources.filter(source => ['email','emails'].includes(source.kind)).length,
      github = sources.filter(source => source.kind === 'github_pr').length, captures = sources.length - emails - github;
    return [emails ? emails + (emails === 1 ? ' email' : ' emails') : '',captures ? captures + (captures === 1 ? ' capture' : ' captures') : '',
      github ? github + (github === 1 ? ' GitHub PR' : ' GitHub PRs') : ''].filter(Boolean).join(' · ');
  }
  function coverage(source) {
    if (source.kind === 'github_pr') return 'PR metadata, checks, workflows and review status'
      + (source.coverage === 'partial' ? ' · Partial coverage' : '')
      + (source.coverage_detail ? ' · ' + source.coverage_detail : ' · Code, diffs, comments and logs are not included.');
    const label = source.coverage === 'full' || source.coverage === 'readable' ? 'Full text' : source.coverage === 'unavailable' ? 'Unavailable'
      : source.coverage === 'not_read' ? 'Text checked when selected' : 'Partial text';
    const included = source.attachments.filter(attachment => attachment.included === true).length;
    const count = source.attachments.length || Number(source.attachment_count || 0);
    return label + (count ? ' · ' + included + ' of ' + count + ' attachments included' : '')
      + (source.coverage_detail ? ' · ' + source.coverage_detail : '');
  }
  function clear(persist = true) {
    const cid = selected?.conversationId || restoring?.conversationId || conversation();
    generation++; restoring?.controller.abort(); restoring = null; selected = null;
    if (persist && positive(cid)) save({cleared:true},cid);
    renderStrip();
  }
  function renderStrip() {
    strip.replaceChildren(); strip.hidden = !selected && !restoring; reserveSpace();
    if (strip.hidden) return;
    const header = node('div',undefined,'vp3-source-strip-header');
    header.append(node('strong',restoring ? 'Restoring your sources…' : selected.group.available ? 'Sources: ' + summary(selected.group.sources) : 'Sources need review'));
    const clearButton = button('Clear sources','clear'); clearButton.disabled = Boolean(runtime()?.isBusy?.() && !runtime()?.isRestoring?.());
    clearButton.addEventListener('click',() => { if (runtime()?.isBusy?.() && !runtime()?.isRestoring?.()) return; clear(); input.focus(); }); header.append(clearButton); strip.append(header);
    if (restoring) { strip.append(node('p','Your source selection is being checked before your next request.')); return; }
    const group = selected.group, actions = node('div',undefined,'vp3-source-strip-actions');
    if (selected.error) strip.append(node('p',selected.error,'vp3-source-error'));
    if (selected.labelReviewText) {
      const warning = node('div',undefined,'vp3-source-label-warning');warning.append(node('p','Source labels changed. Review the source references in your request.'));
      const accept = button('Keep this request','confirm-labels');accept.disabled = !ready();accept.addEventListener('click',() => {
        if (!ready() || !selected) return;selected.labelReviewText = '';remember();renderStrip();input.focus();
      });warning.append(accept);strip.append(warning);
    }
    if (!group.available) {
      const retry = button('Check sources','retry'); retry.addEventListener('click',() => { void restore(true); });
      actions.append(retry);strip.append(actions);return;
    }
    strip.append(node('p','Included in your next request and follow-up questions.','vp3-source-strip-hint'));
    const chips = node('div',undefined,'vp3-source-chips');
    group.sources.slice(0,3).forEach(source => {
      const control = button(source.label + ' · ' + source.title,'view'); control.title = source.title;
      control.addEventListener('click',() => openReview(group,source.label)); chips.append(control);
    });
    if (group.sources.length > 3) chips.append(node('span','+' + (group.sources.length - 3) + ' more'));
    strip.append(chips);
    const partial = group.sources.filter(source => !['full','readable'].includes(source.coverage)).length;
    const attachmentCount = group.sources.reduce((sum,source) => sum + (source.attachments.length || Number(source.attachment_count || 0)),0);
    const included = group.sources.reduce((sum,source) => sum + source.attachments.filter(item => item.included).length,0);
    if (partial || attachmentCount) strip.append(node('p',[partial ? partial + ' sources have partial coverage' : '',
      attachmentCount ? included + ' of ' + attachmentCount + ' attachments included' : ''].filter(Boolean).join(' · '),'vp3-source-coverage'));
    const review = button('Review / remove','review'); review.addEventListener('click',() => openReview(group));
    const add = button('Add sources','add'); add.addEventListener('click',() => { const bound = runtime()?.mediaCommandContext?.(); if (bound) open('emails',bound); });
    actions.append(review,add);
    if (group.sources.some(source => source.kind === 'github_pr')) {
      const watch = button('Watch selected PRs','watch');watch.disabled = !ready();
      watch.addEventListener('click',() => openWatchReview(group));actions.append(watch);
    }
    strip.append(actions);
    if (selected.unconfirmed) {
      const recovery = node('div',undefined,'vp3-source-recovery');
      recovery.append(node('p','The previous request has no confirmed response here. Sending it again checks that same request.'));
      const check = button(selected.checking ? 'Checking saved result…' : 'Check saved result','check-result');check.disabled = selected.checking || !ready();
      check.addEventListener('click',() => { void checkSavedResult(); });recovery.append(check);
      if (selected.checked) {
        recovery.append(node('p','If you prepare a new request, another analysis can run when you send. The earlier request may still complete.'));
        const restart = button('Prepare a new request','new-request');restart.disabled = !ready();restart.addEventListener('click',() => {
          if (!ready() || !selected?.checked) return;
          selected.requestId = '';selected.requestText = '';selected.error = '';selected.unconfirmed = false;selected.checked = false;remember();renderStrip();input.focus();
        });recovery.append(restart);
      }
      strip.append(recovery);
    }
    const presets = node('div',undefined,'vp3-source-presets');presets.setAttribute('aria-label','Suggested source requests');
    for (const [title,prompt] of [['Summarize','Summarize the key findings across these sources. Cite the supporting sources and identify missing information.'],
      ['Compare','Compare these sources in a table. Explain the meaningful differences and cite the supporting sources.'],
      ['Find commitments','Find actions and commitments across these sources. Include owners, dates, unresolved questions, and source citations.'],
      ['Prepare a report','Prepare a report from these sources with key findings, actions and follow-ups, open questions, and a recommended next step. Cite the sources.']]) {
      const use = button(title,'preset');use.addEventListener('click',() => {
        if (!ready()) return;
        if (input.value.trim()) { notice('Your draft is kept. Clear it before choosing a suggested request.');input.focus();return; }
        input.value = prompt;input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();
      });presets.append(use);
    }
    if (!selected.used) strip.append(presets);
  }
  function close(session = active, reason = 'cancelled') {
    if (!session || session.closed) return;
    const current = boundCurrent(session.bound); session.closed = true; session.serial++; clearInterval(session.timer);
    session.controller.abort();session.operation?.abort();session.dialog.remove(); if (active === session) active = null;
    if (current && ['cancelled','selected'].includes(reason)) {
      const target = reason === 'selected' ? input : session.returnFocus;
      if (target?.isConnected && !target.disabled) target.focus({preventScroll:true});
    }
  }
  function sessionCurrent(session) { return active === session && !session.closed && session.dialog.open && boundCurrent(session.bound); }
  function setStatus(session,text,error = false) { session.status.textContent = text; session.status.classList.toggle('vp3-source-error',error); }
  function createSession(bound,title) {
    if (!boundCurrent(bound)) return null;
    if (active) close(active,'replaced');
    const dialog = node('dialog',undefined,'vp3-source-dialog');dialog.dataset.sourceDialog = '';dialog.setAttribute('aria-labelledby','vp3SourceTitle');
    const header = node('header',undefined,'vp3-source-header'), heading = node('h2',title);heading.id = 'vp3SourceTitle';
    const dismiss = button('Close','close'); header.append(heading,dismiss);
    const controls = node('div',undefined,'vp3-source-controls'), status = node('p','','vp3-source-status');status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    const content = node('div',undefined,'vp3-source-content');content.dataset.sourceContent = '';
    const footer = node('footer',undefined,'vp3-source-footer'); dialog.append(header,controls,status,content,footer);
    const session = {bound,dialog,heading,controls,status,content,footer,returnFocus:document.activeElement,closed:false,controller:new AbortController(),serial:0,
      operation:null,timer:0,selected:new Map(),rows:[],kind:'emails',scope:'chat',queries:{emails:'',capture:'',github:''},next:null,loading:false,
      repositories:null,repositoryId:0,repositoryQuery:'',repositoryAvailable:true,repositoryTruncated:false};
    dismiss.addEventListener('click',() => close(session));dialog.addEventListener('cancel',event => { event.preventDefault();close(session); });
    dialog.addEventListener('close',() => close(session));document.body.append(dialog);
    if (typeof dialog.showModal !== 'function') { dialog.remove();return null; }
    active = session;try { dialog.showModal(); } catch { close(session);return null; }
    session.timer = setInterval(() => { if (!sessionCurrent(session)) close(session,'stale'); },200);
    return session;
  }
  function selectionValue(source) {
    return {ref:source.ref,review_ids:source.attachments?.filter(item => item.included && typeof item.review_id === 'string').map(item => item.review_id) || []};
  }
  function syncFooter(session) {
    session.footer.replaceChildren();
    const count = session.selected.size;
    session.footer.append(node('span',count + ' selected · up to ' + maxSources));
    const review = button(session.loading ? 'Checking sources…' : 'Add selected','use');review.disabled = !count || session.loading;
    review.addEventListener('click',() => { void reviewSelection(session); });session.footer.append(review);
  }
  function choose(session,item,checked) {
    if (!sessionCurrent(session) || session.loading) return false;
    if (!checked) session.selected.delete(item.key);
    else if (!session.selected.has(item.key) && session.selected.size >= maxSources) { setStatus(session,'Choose up to ' + maxSources + ' sources for one request.',true); return false; }
    else if (!session.selected.has(item.key)) session.selected.set(item.key,{...item,selection:{ref:item.ref,review_ids:[]}});
    syncFooter(session);return true;
  }
  function renderRows(session) {
    session.content.replaceChildren();
    const list = node('ul',undefined,'vp3-source-list');list.setAttribute('aria-label',session.kind === 'emails' ? 'Email search results' : session.kind === 'github' ? 'GitHub PR search results' : 'Annotated captures');
    for (const item of session.rows) {
      const row = node('li',undefined,'vp3-source-row'), label = node('label',undefined,'vp3-source-select');
      const check = node('input');check.type = 'checkbox';check.checked = session.selected.has(item.key);check.disabled = session.loading || item.available === false;
      check.dataset.sourceKey = item.key;const title = node('strong',item.title);label.append(check,title);
      check.addEventListener('change',() => { if (!choose(session,item,check.checked)) check.checked = session.selected.has(item.key); });
      const meta = [item.kind === 'github_pr' ? [item.github?.repository,item.github?.number ? '#' + item.github.number : '',item.github?.state].filter(Boolean).join(' · ') : '',item.from,item.received_at || item.date].filter(Boolean).join(' · ');
      const description = node('div',undefined,'vp3-source-row-body');description.append(label);
      if (meta) description.append(node('p',meta,'vp3-source-meta'));
      if (item.source_chat_id && item.source_chat_id !== conversation()) description.append(node('p','From: ' + (item.source_chat_title || 'Chat ' + item.source_chat_id),'vp3-source-origin'));
      if (item.snippet) description.append(node('p',item.snippet,'vp3-source-snippet'));
      const detail = item.kind === 'github_pr' ? 'PR status evidence is checked when added. No code or diffs.'
        : [item.coverage === 'not_read' ? 'Message text checked when added' : item.coverage && !['full','readable'].includes(item.coverage) ? 'Partial text' : '',item.attachment_count ? item.attachment_count + ' attachments available' : ''].filter(Boolean).join(' · ');
      if (detail) description.append(node('p',detail,'vp3-source-coverage'));
      row.append(description);const actions = node('div',undefined,'vp3-source-row-actions');
      const preview = button('Preview','preview');preview.disabled = session.loading;preview.addEventListener('click',() => { void previewSource(session,item); });actions.append(preview);
      if (session.kind === 'emails') { const expand = button('Include conversation','thread');expand.disabled = session.loading;
        expand.addEventListener('click',() => { void expandThread(session,item); });actions.append(expand); }
      row.append(actions);list.append(row);
    }
    session.content.append(list);
    if (!session.rows.length && !session.loading) session.content.append(node('p',session.kind === 'github' && !positive(session.repositoryId)
      ? session.repositoryAvailable ? 'Choose a repository to browse its PRs.' : 'GitHub PR sources are unavailable with the current connection and permissions.'
      : 'No matching ' + (session.kind === 'emails' ? 'emails' : session.kind === 'github' ? 'PRs' : 'captures') + '. Try another search.','vp3-source-empty'));
    if (session.next) { const more = button('Load more','more');more.disabled = session.loading;more.addEventListener('click',() => { void load(session,true); });session.content.append(more); }
    syncFooter(session);
  }
  async function load(session,more = false) {
    if (!sessionCurrent(session)) return;
    if (session.kind === 'github') {
      if (!Array.isArray(session.repositories)) return loadRepositories(session);
      if (!positive(session.repositoryId)) { session.rows = [];session.next = null;renderRows(session);return; }
    }
    session.operation?.abort();const controller = new AbortController();session.operation = controller;
    const serial = ++session.serial;session.loading = true;setStatus(session,session.kind === 'emails' ? 'Loading emails…' : session.kind === 'github' ? 'Loading GitHub PRs…' : 'Loading captures…');renderRows(session);
    try {
      const data = await api('list',{kind:session.kind,query:session.queries[session.kind],cursor:more ? session.next : null,
        ...(session.kind === 'github' ? {repository_id:session.repositoryId} : {scope:session.scope})},
        () => sessionCurrent(session) && session.serial === serial,controller.signal);
      if (!Array.isArray(data.items) || data.items.length > 50) throw new Error('The source list could not be read.');
      const rows = data.items.map(sourceValue);if (rows.some(item => !item)) throw new Error('The source list contained an invalid item.');
      session.rows = [...new Map([...(more ? session.rows : []),...rows].map(item => [item.key,item])).values()];
      session.next = typeof data.next_cursor === 'string' && data.next_cursor.length <= 12000 ? data.next_cursor : null;
      setStatus(session,session.rows.length + ' results' + (session.selected.size ? ' · ' + session.selected.size + ' selected' : '')
        + (['limited','partial'].includes(data.coverage) || data.truncated === true
          ? session.kind === 'github' ? ' · Results are limited. Narrow your search for a specific PR.' : ' · Some unavailable sources are omitted.' : ''));
    } catch (error) { if (sessionCurrent(session) && serial === session.serial && error.name !== 'AbortError') {
      if (session.kind === 'github' && [401,403,404,409,419].includes(Number(error.status))) {
        session.rows = [];session.next = null;
        if ([401,403,419].includes(Number(error.status))) withdrawGitHubSources(session);
      }
      setStatus(session,errorText(error),true);const retry = button('Try again','retry');retry.addEventListener('click',() => { void load(session,more); });session.status.append(' ',retry);
    }} finally { if (sessionCurrent(session) && serial === session.serial) { session.loading = false;session.operation = null;renderRows(session); } }
  }
  function pickerControls(session) {
    session.previewKind = null;session.reviewGroup = null;
    session.controls.replaceChildren();
    const tabs = node('div',undefined,'vp3-source-tabs');tabs.setAttribute('role','group');tabs.setAttribute('aria-label','Source type');
    for (const [kind,label] of [['emails','Emails'],['capture','Captures'],['github','GitHub']]) { const tab = button(label,kind);tab.setAttribute('aria-pressed',String(kind === session.kind));
      tab.addEventListener('click',() => { if (session.kind === kind) return;session.kind = kind;session.rows = [];session.next = null;pickerControls(session);void load(session); });tabs.append(tab); }
    const searchForm = node('form',undefined,'vp3-source-search');searchForm.setAttribute('role','search');
    const query = node('input');query.type = 'search';query.maxLength = 500;query.value = session.queries[session.kind];query.placeholder = session.kind === 'emails' ? 'Search sender, subject, or email text' : session.kind === 'github' ? 'Search PR titles or enter #123' : 'Search passages, notes, or subjects';query.setAttribute('aria-label','Search ' + (session.kind === 'emails' ? 'emails' : session.kind === 'github' ? 'GitHub PRs' : 'captures'));
    const search = button('Search','search');search.type = 'submit';searchForm.append(query,search);
    searchForm.addEventListener('submit',event => { event.preventDefault();session.queries[session.kind] = query.value.trim();session.rows = [];session.next = null;void load(session); });
    session.controls.append(tabs);
    if (session.kind === 'github') {
      const repositoryForm = node('form',undefined,'vp3-source-search');repositoryForm.setAttribute('role','search');
      const repositoryQuery = node('input');repositoryQuery.type = 'search';repositoryQuery.maxLength = 200;
      repositoryQuery.placeholder = 'Find a connected repository';repositoryQuery.value = session.repositoryQuery;repositoryQuery.setAttribute('aria-label','Search GitHub repositories');
      const find = button('Find repositories','repositories');find.type = 'submit';repositoryForm.append(repositoryQuery,find);
      repositoryForm.addEventListener('submit',event => { event.preventDefault();session.repositoryQuery = repositoryQuery.value.trim();void loadRepositories(session); });
      const label = node('label','Repository ','vp3-source-scope'), select = node('select');select.setAttribute('aria-label','GitHub repository');
      const placeholder = node('option','Choose a repository');placeholder.value = '';select.append(placeholder);
      for (const repository of session.repositories || []) { const option = node('option',repository.full_name);option.value = String(repository.id);select.append(option); }
      select.value = String(session.repositoryId || '');select.disabled = session.loading || !session.repositoryAvailable;
      select.addEventListener('change',() => { session.repositoryId = Number(select.value);session.rows = [];session.next = null;void load(session); });label.append(select);
      session.controls.append(repositoryForm,label,node('p','Recent PRs include open, closed and merged. Select the exact PRs to review their status evidence.','vp3-source-github-hint'));
      if (session.repositoryTruncated) session.controls.append(node('p','Showing up to 20 matching repositories. Refine the repository search to find another.','vp3-source-coverage'));
    }
    session.controls.append(searchForm);
    if (session.kind === 'capture') {
      const label = node('label','Search in ','vp3-source-scope'), scope = node('select');scope.setAttribute('aria-label','Capture Chat scope');
      for (const [value,text] of [['chat','This Chat'],['agent','All my Chats with this Agent']]) { const option = node('option',text);option.value = value;scope.append(option); }
      scope.value = session.scope;scope.addEventListener('change',() => { session.scope = scope.value;session.rows = [];session.next = null;void load(session); });label.append(scope);session.controls.append(label);
    }
  }
  function withdrawGitHubSources(session,broadcast = true) {
    for (const [key,item] of session?.selected || []) if (item.kind === 'github_pr') session.selected.delete(key);
    const ids = new Set();
    if (selected?.group.sources?.some(source => source.kind === 'github_pr')) ids.add(selected.group.id);
    for (const element of thread.querySelectorAll('[data-chat-message-id]'))
      if (element._vp3ChatSources?.sources?.some(source => source.kind === 'github_pr')) ids.add(element._vp3ChatSources.id);
    for (const id of ids) withdrawGroup(id);
    if (broadcast) { githubAuthority++;window.dispatchEvent(new CustomEvent('vp3:github-access-changed',{detail:{origin:'sources'}})); }
  }
  async function loadRepositories(session) {
    if (!sessionCurrent(session) || session.kind !== 'github') return;
    session.operation?.abort();const controller = new AbortController();session.operation = controller;const serial = ++session.serial;
    const current = () => sessionCurrent(session) && session.kind === 'github' && session.serial === serial;
    session.loading = true;session.rows = [];session.next = null;setStatus(session,'Checking GitHub repositories…');pickerControls(session);renderRows(session);
    let browse = false;
    try {
      const data = await api('github_repositories',{query:session.repositoryQuery},current,controller.signal);
      if (typeof data.available !== 'boolean' || !Array.isArray(data.repositories) || data.repositories.length > 20
        || data.repositories.some(repository => !positive(repository.id) || typeof repository.full_name !== 'string' || repository.full_name.length > 300)
        || new Set(data.repositories.map(repository => repository.id)).size !== data.repositories.length) throw new Error('The repository list could not be verified.');
      session.repositories = data.repositories;session.repositoryAvailable = data.available;session.repositoryTruncated = data.truncated === true;
      if (!data.available) { session.repositoryId = 0;withdrawGitHubSources(session); }
      else if (!session.repositories.some(repository => repository.id === session.repositoryId))
        session.repositoryId = positive(data.default_repository_id) && session.repositories.some(repository => repository.id === data.default_repository_id) ? data.default_repository_id : 0;
      setStatus(session,!data.available ? 'Connect GitHub and allow Agent reading in Connections to select PRs.'
        : !session.repositories.length ? 'No matching connected repositories. Try another repository search.'
        : 'Choose a repository, then search or select recent PRs.');
      browse = data.available && positive(session.repositoryId);
    } catch (error) { if (current() && error.name !== 'AbortError') {
      if ([401,403,419].includes(Number(error.status))) { session.repositories = [];session.repositoryId = 0;session.repositoryAvailable = false;withdrawGitHubSources(session); }
      setStatus(session,errorText(error),true);const retry = button('Check repositories','retry');retry.addEventListener('click',() => { void loadRepositories(session); });session.status.append(' ',retry);
    }} finally { if (current()) { session.loading = false;session.operation = null;pickerControls(session);renderRows(session);if (browse) void load(session); } }
  }
  async function expandThread(session,item) {
    if (!sessionCurrent(session) || session.loading) return;
    session.operation?.abort();const controller = new AbortController();session.operation = controller;const serial = ++session.serial;
    const current = () => sessionCurrent(session) && serial === session.serial;
    session.loading = true;renderRows(session);setStatus(session,'Checking the conversation…');
    try {
      const data = await api('thread',{ref:item.ref},current,controller.signal);
      if (!Array.isArray(data.items) || data.items.length > maxSources) throw new Error('This conversation is too large. Select its emails individually.');
      if (data.truncated === true || ['limited','partial'].includes(data.coverage) || Number(data.total_count || data.count || data.items.length) > data.items.length)
        throw new Error('This conversation has more emails than can be included together. Select individual emails from search.');
      const items = data.items.map(sourceValue);if (!items.length || items.some(value => !value)) throw new Error('The conversation could not be read.');
      const combined = new Map(session.selected);
      for (const value of items) if (!combined.has(value.key)) combined.set(value.key,{...value,selection:{ref:value.ref,review_ids:[]}});
      if (combined.size > maxSources) throw new Error('This conversation would exceed ' + maxSources + ' selected sources. Remove some selections first.');
      session.selected = combined;session.rows = [...new Map([...session.rows,...items].map(value => [value.key,value])).values()];
      setStatus(session,items.length + ' emails from this conversation selected. Review the exact messages before sending.');
    } catch (error) { if (current() && error.name !== 'AbortError') setStatus(session,errorText(error),true); }
    finally { if (current()) { session.loading = false;session.operation = null;renderRows(session); } }
  }
  function attachmentReview(attachment) {
    const review = attachment.saved_review;if (!review || typeof review !== 'object') return null;
    const details = node('details',undefined,'vp3-source-attachment-review');details.append(node('summary','Read saved review · ' + String(attachment.name || 'Attachment')));
    if (typeof review.summary === 'string') details.append(node('p',review.summary.slice(0,12000),'vp3-source-text'));
    if (Array.isArray(review.facts) && review.facts.length) {
      const list = node('ul');for (const fact of review.facts.slice(0,40)) if (typeof fact?.text === 'string')
        list.append(node('li',fact.text.slice(0,4000) + (positive(fact.page) ? ' (page ' + fact.page + ')' : '')));details.append(list);
    }
    if (Array.isArray(review.questions) && review.questions.length) { details.append(node('h4','Open questions'));const list = node('ul');
      for (const question of review.questions.slice(0,20)) if (typeof question === 'string') list.append(node('li',question.slice(0,2000)));details.append(list); }
    return details;
  }
  function sourceDetails(source, {attachments = true} = {}) {
    const card = node('article',undefined,'vp3-source-detail');card.dataset.sourceLabel = source.label;
    card.append(node('h3',source.label + ' · ' + source.title));
    if (source.from || source.date || source.received_at) card.append(node('p',[source.from,source.date || source.received_at].filter(Boolean).join(' · '),'vp3-source-meta'));
    if (source.source_chat_id && source.source_chat_id !== conversation()) card.append(node('p','From: ' + (source.source_chat_title || 'Chat ' + source.source_chat_id),'vp3-source-origin'));
    card.append(node('p',coverage(source),'vp3-source-coverage'));
    if (source.text || source.snippet) { const excerpt = node('div',source.text || source.snippet,'vp3-source-text');card.append(excerpt); }
    if (source.note) { card.append(node('h4','Your annotation'),node('p',source.note,'vp3-source-text')); }
    if (attachments && source.attachments.length) {
      card.append(node('h4','Attachment coverage'));
      for (const attachment of source.attachments) { card.append(node('p',String(attachment.name || 'Attachment') + ' · '
        + (attachment.included ? 'Included saved review · ' + String(attachment.coverage || 'reviewed') : 'Not included'),'vp3-source-coverage'));
        const details = attachment.included ? attachmentReview(attachment) : null;if (details) card.append(details);
      }
    }
    if (source.view_url) { const link = node('a',source.view_url.includes('source_group=') ? 'Open source details' : 'Open source Chat','vp3-source-link');link.href = source.view_url;card.append(link); }
    return card;
  }
  async function previewSource(session,item) {
    if (!sessionCurrent(session) || session.loading) return;
    session.operation?.abort();const controller = new AbortController();session.operation = controller;const serial = ++session.serial;
    const current = () => sessionCurrent(session) && serial === session.serial;
    session.loading = true;renderRows(session);setStatus(session,'Reading source preview…');
    try {
      const data = await api('preview',{ref:item.ref},current,controller.signal);
      const source = sourceValue(data.source,0);if (!source) throw new Error('The source preview could not be read.');
      session.previewKind = source.kind;
      session.loading = false;session.controls.replaceChildren();session.content.replaceChildren();
      const back = button('Back to results','back');back.addEventListener('click',() => { pickerControls(session);renderRows(session);setStatus(session,session.selected.size + ' selected'); });session.controls.append(back);
      const details = sourceDetails(source,{attachments:false}), selectedControl = node('label',undefined,'vp3-source-select');
      const check = node('input');check.type = 'checkbox';check.checked = session.selected.has(item.key);selectedControl.append(check,node('span','Include this source'));
      check.addEventListener('change',() => { if (!choose(session,item,check.checked)) check.checked = session.selected.has(item.key); });details.prepend(selectedControl);
      if (source.attachments.length) {
        details.append(node('h4','Attachments'),node('p','Include an existing attachment review when available. Selecting an email alone includes its message text.'));
        for (const attachment of source.attachments) {
          const row = node('label',undefined,'vp3-source-attachment');const pick = node('input');pick.type = 'checkbox';
          const reviewId = typeof attachment.review_id === 'string' ? attachment.review_id : '';
          pick.disabled = !reviewId || attachment.coverage === 'unavailable';pick.checked = Boolean(session.selected.get(item.key)?.selection.review_ids.includes(reviewId));
          row.append(pick,node('span',String(attachment.name || 'Attachment') + ' · ' + (reviewId ? String(attachment.coverage || 'Reviewed') : 'No saved review; not included')));
          pick.addEventListener('change',() => {
            if (!session.selected.has(item.key) && !choose(session,item,true)) { pick.checked = false;return; }check.checked = true;
            const values = session.selected.get(item.key).selection.review_ids;
            session.selected.get(item.key).selection.review_ids = pick.checked ? [...new Set([...values,reviewId])] : values.filter(value => value !== reviewId);
          });details.append(row);const saved = attachmentReview(attachment);if(saved)details.append(saved);
        }
      }
      session.content.append(details);setStatus(session,'Previewing the selected source.');syncFooter(session);
    } catch (error) { if (current() && error.name !== 'AbortError') { session.loading = false;renderRows(session);setStatus(session,errorText(error),true); } }
    finally { if (current()) session.operation = null; }
  }
  async function reviewSelection(session) {
    if (!sessionCurrent(session) || session.loading || !session.selected.size) return;
    if (window.VP3ImageComposer?.hasSelection?.() || runtime()?.hasGmailCaptureDraft?.()) {
      setStatus(session,'Finish or remove the current image or capture attachment before using this source group.',true);return;
    }
    session.operation?.abort();const controller = new AbortController();session.operation = controller;const serial = ++session.serial;
    const current = () => sessionCurrent(session) && serial === session.serial;
    const selections = [...session.selected.values()].map(item => ({ref:item.selection.ref,review_ids:[...item.selection.review_ids]}));
    session.loading = true;renderRows(session);setStatus(session,'Preparing the exact selected sources…');
    try {
      const data = await api('review',{selections},current,controller.signal);
      const group = publicGroup(data.group);if (!group || !group.available) throw new Error('Some selected sources are unavailable. Review your selection.');
      const previous = selected?.group.id === group.id && selected.group.revision === group.revision ? selected : null;
      const oldLabels = new Map((selected?.group.sources || []).map(source => [source.key,source.label]));
      const changedLabels = !previous && /\b(?:S[1-9]\d?|(?:source|reference)\s+[1-9]\d?)\b/i.test(input.value)
        && [...oldLabels].some(([key,label]) => group.sources.find(source => source.key === key)?.label !== label);
      selected = {...(previous || {requestId:'',requestText:''}),group,conversationId:conversation(),
        labelReviewText:changedLabels ? input.value.trim() : previous?.labelReviewText || ''};generation++;remember();renderStrip();close(session,'selected');
      notice('Sources attached. Review the selection, then write your request and send.');
    } catch (error) { if (current() && error.name !== 'AbortError') setStatus(session,errorText(error),true); }
    finally { if (current()) { session.loading = false;session.operation = null;renderRows(session); } }
  }
  function open(kind,bound,{query = ''} = {}) {
    if (!['emails','capture','github'].includes(kind) || !boundCurrent(bound)) return false;
    if (restoring) { notice('Wait for your source selection to finish restoring.');return false; }
    if (window.VP3ImageComposer?.hasSelection?.() || runtime()?.hasGmailCaptureDraft?.()) {
      notice('Finish or remove the current image or capture attachment before selecting a source group.');return false;
    }
    const session = createSession(bound,'Choose sources');if (!session) return false;
    session.kind = kind;session.queries[kind] = String(query).slice(0,500);
    const group = selected?.group.available && selected.conversationId === conversation() ? selected.group : null;
    const start = value => {
      if (!sessionCurrent(session)) return;
      if (value) for (const source of value.sources) session.selected.set(source.key,{...source,selection:selectionValue(source)});
      session.loading = false;pickerControls(session);syncFooter(session);void load(session);
    };
    if (group) {
      session.loading = true;setStatus(session,'Checking your selected sources…');syncFooter(session);
      void api('get',{group_id:group.id},() => sessionCurrent(session),session.controller.signal).then(data => {
        const current = publicGroup(data.group);if (!current || !current.available || current.id !== group.id || current.revision !== group.revision)
          throw Object.assign(new Error('The selected sources changed. Review or remove this group.'),{status:409});
        if (selected?.group.id === group.id) { selected.group = current;renderStrip(); }
        start(current);
      }).catch(error => {
        if (!sessionCurrent(session) || error.name === 'AbortError') return;
        if ([403,404,409].includes(Number(error.status))) withdrawGroup(group.id);
        session.loading = false;setStatus(session,errorText(error),true);
        const retry = button('Check again','retry');retry.addEventListener('click',() => { close(session,'replaced');open(kind,bound,{query}); });session.footer.replaceChildren(retry);
      });
    } else start(null);
    return true;
  }
  function openReview(group,label) {
    const value = publicGroup(group), bound = runtime()?.mediaCommandContext?.();if (!value || !bound) return false;
    const session = createSession(bound,'Review sources');if (!session) return false;
    session.loading = true;setStatus(session,'Checking source access…');
    void api('get',{group_id:value.id},() => sessionCurrent(session),session.controller.signal).then(data => {
      const current = publicGroup(data.group);if (!current || current.id !== value.id || value.available && current.available && current.revision !== value.revision) throw new Error('This source group could not be verified.');
      if (!current.available) { withdrawGroup(current.id);setStatus(session,'These sources are no longer available.',true);return; }
      renderReview(session,current,label);
    }).catch(error => {
      if (!sessionCurrent(session) || error.name === 'AbortError') return;
      if ([403,404,409].includes(Number(error.status))) withdrawGroup(value.id);
      setStatus(session,errorText(error),true);
      const retry = button('Check again','retry');retry.addEventListener('click',() => { close(session,'replaced');openReview(value,label); });session.footer.append(retry);
    }).finally(() => { session.loading = false; });
    return true;
  }
  function renderReview(session,value,label) {
    if (!sessionCurrent(session)) return;
    session.reviewGroup = value;
    if (selected?.group.id === value.id && selected.group.revision === value.revision) { selected.group = value;renderStrip(); }
    setStatus(session,'Read the exact selected content and coverage before sending.');
    session.content.replaceChildren();session.controls.append(node('p',summary(value.sources) + ' · exact reviewed selection'));
    for (const source of value.sources) {
      const card = sourceDetails(source);
      if (selected?.group.id === value.id) {
        const remove = button('Remove ' + source.label,'remove');remove.addEventListener('click',() => {
          if (!sessionCurrent(session)) return;
          const remaining = value.sources.filter(item => item.key !== source.key);
          if (!remaining.length) { clear();close(session,'selected');return; }
          session.selected = new Map(remaining.map(item => [item.key,{...item,selection:selectionValue(item)}]));void reviewSelection(session);
        });card.append(remove);
      }
      session.content.append(card);
    }
    const done = button('Done','done');done.addEventListener('click',() => close(session,'selected'));session.footer.append(done);
    if (value.sources.some(source => source.kind === 'github_pr')) {
      const watch = button('Watch selected PRs','watch');watch.addEventListener('click',() => { close(session,'replaced');openWatchReview(value); });session.footer.append(watch);
    }
    if (label) session.content.querySelector('[data-source-label="' + label + '"]')?.scrollIntoView({block:'start'});
  }
  function openWatchReview(group) {
    const bound = runtime()?.mediaCommandContext?.();
    if (!bound || !boundCurrent(bound)) return false;
    if (typeof window.VP3ChatGitHubWatches?.openReview !== 'function') { notice('GitHub watch controls are unavailable. Reload Chat and try again.');return false; }
    return window.VP3ChatGitHubWatches.openReview(group,bound);
  }
  function withdrawGroup(id) {
    const unavailable = {id,available:false,owner_user_id:Number(account.owner),agent_id:account.agent,conversation_id:conversation(),sources:[],count:0};
    for (const element of thread.querySelectorAll('[data-chat-message-id]')) if (element._vp3ChatSources?.id === id) bindMessage(element,unavailable);
    if (selected?.group.id === id) { selected.group = {...unavailable,revision:selected.group.revision};selected.error = 'Source access changed. Review or remove this group.';renderStrip(); }
  }
  async function restore(force = false) {
    const cid = conversation();if (!privateScope(cid) || !runtime()?.isReady?.() || runtime()?.isBusy?.() || restoring || selected && !force) return;
    let record = saved(cid);
    if (record?.binding !== account.binding) record = null;
    if (!record) {
      const latest = [...thread.querySelectorAll('[data-chat-message-id]')].filter(element => Number(element.dataset.chatConversationId) === cid)
        .sort((a,b) => Number(b.dataset.chatMessageId) - Number(a.dataset.chatMessageId))[0];
      const group = publicGroup(latest?._vp3ChatSources,cid);
      if (group) record = {group_id:group.id,revision:group.revision};
    }
    if (!record || record.cleared || !groupId(record.group_id) || !revisionId(record.revision)) return;
    const state = {conversationId:cid,controller:new AbortController(),epoch:++generation};restoring = state;renderStrip();
    const current = () => restoring === state && generation === state.epoch && privateScope(cid);
    try {
      const data = await api('get',{group_id:record.group_id},current,state.controller.signal);
      const group = publicGroup(data.group,cid);if (!group || group.id !== record.group_id) throw new Error('The source group could not be verified. Select the sources again.');
      if (!group.available || group.revision !== record.revision) throw Object.assign(new Error('The source group changed. Select the sources again.'),{status:409});
      selected = {group,conversationId:cid,requestId:groupId(record.request_id) ? record.request_id : '',requestText:String(record.request_text || '').slice(0,32000),unconfirmed:record.unconfirmed === true,used:record.used === true,
        labelReviewText:String(record.label_review_text || '').slice(0,32000)};
      remember();
    } catch (error) { if (current() && error.name !== 'AbortError') {
      selected = {conversationId:cid,requestId:'',requestText:'',error:errorText(error),
        group:{id:record.group_id,revision:record.revision,owner_user_id:Number(account.owner),agent_id:account.agent,conversation_id:cid,available:false,sources:[],count:0}};
      if ([403,404,409].includes(Number(error.status))) withdrawGroup(record.group_id);
    }
    } finally { if (restoring === state) { restoring = null;renderStrip(); } }
  }
  function requestContext(cid,message) {
    if (restoring) throw new Error('Wait for your source selection to finish restoring.');
    if (!selected) return null;
    if (!privateScope(cid) || cid !== selected.conversationId || !ready() || !selected.group.available)
      throw new Error('Review or remove the selected sources before sending.');
    if (window.VP3ImageComposer?.hasSelection?.() || runtime()?.hasGmailCaptureDraft?.())
      throw new Error('Choose either this source group or the current image/capture attachment for this request.');
    const text = String(message || '').trim();
    if (!text) return null;
    if (selected.labelReviewText && selected.labelReviewText === text) throw new Error('Source labels changed. Review your request, then edit it or choose Keep this request before sending.');
    selected.labelReviewText = '';
    if (!selected.requestId || selected.requestText !== text) {
      const bytes = new Uint8Array(16);crypto.getRandomValues(bytes);selected.requestId = [...bytes].map(byte => byte.toString(16).padStart(2,'0')).join('');selected.requestText = text;
      selected.unconfirmed = false;selected.checked = false;selected.error = '';remember();
    }
    return {group_id:selected.group.id,revision:selected.group.revision,request_id:selected.requestId};
  }
  function validateResponse(data,request,cid) {
    const group = publicGroup(data?.chat_sources_v1,cid);
    return Boolean(group && group.available && group.id === request.group_id && group.revision === request.revision
      && data.conversation_id === cid && data.agent_id === account.agent && positive(data.user_message_id) && positive(data.assistant_message_id)
      && data.chat_sources_request_id === request.request_id
      && data.user_message_id !== data.assistant_message_id && group.user_message_id === data.user_message_id && group.assistant_message_id === data.assistant_message_id);
  }
  function consume(data,request) {
    if (!request || !selected || selected.requestId !== request.request_id || !validateResponse(data,request,selected.conversationId)) return;
    selected.group = publicGroup(data.chat_sources_v1);selected.requestId = '';selected.requestText = '';selected.error = '';selected.unconfirmed = false;selected.checked = false;selected.used = true;remember();renderStrip();
  }
  function failed(error,request) {
    if (!selected || selected.requestId !== request?.request_id || !privateScope(selected.conversationId)) return;
    const uncertain = /already submitted|not confirmed|will not run again/i.test(String(error?.message || ''));
    if ([403,404,409].includes(Number(error?.status)) && !uncertain) {
      const group = selected.group;
      withdrawGroup(group.id);
      selected.group = {id:group.id,revision:group.revision,owner_user_id:Number(account.owner),agent_id:account.agent,
        conversation_id:selected.conversationId,available:false,sources:[],count:0};
      selected.error = errorText(error);renderStrip();
    } else { selected.error = errorText(error);selected.unconfirmed = true;selected.checked = false;remember();renderStrip(); }
  }
  async function checkSavedResult() {
    if (!ready() || !selected?.unconfirmed || selected.checking) return;
    const snapshot = selected,cid = conversation(),id = snapshot.requestId;snapshot.checking = true;renderStrip();
    try {
      await runtime()?.syncConversation?.(cid);
      if (selected !== snapshot || !privateScope(cid)) return;
      const result = [...thread.querySelectorAll('[data-chat-message-role="assistant"]')].find(element =>
        element._vp3ChatSources?.id === snapshot.group.id && element._vp3ChatSources?.request_id === id);
      if (result) {
        const prompt = snapshot.requestText;snapshot.requestId = '';snapshot.requestText = '';snapshot.error = '';snapshot.unconfirmed = false;
        if (input.value.trim() === prompt) { input.value = '';input.dispatchEvent(new Event('input',{bubbles:true})); }
        remember();result.scrollIntoView({block:'start'});notice('The saved response is available in this Chat. No new analysis was started.');
      } else { snapshot.checked = true;notice('No saved response is available yet. You can check again or explicitly prepare a new request.'); }
    } catch (error) { if (selected === snapshot && privateScope(cid)) { snapshot.error = errorText(error);snapshot.checked = false; } }
    finally { if (selected === snapshot) { snapshot.checking = false;renderStrip(); } }
  }
  async function openDestination() {
    if (!destination || destination.opened || destination.pending || !ready()) return;
    const cid = conversation(),epoch = generation;destination.pending = true;
    try {
      const data = await api('get',{group_id:destination.id},() => privateScope(cid) && generation === epoch);
      const group = publicGroup(data.group);if (!group) throw new Error('The linked source group could not be verified.');
      if (openReview(group,destination.label)) { destination.opened = true;
        const url = new URL(location.href);url.searchParams.delete('source_group');url.searchParams.delete('source');history.replaceState(null,'',url.pathname + url.search + url.hash);
      }
    } catch (error) { if (privateScope(cid) && error.name !== 'AbortError') { destination.opened = true;notice(errorText(error)); } }
    finally { destination.pending = false; }
  }
  async function openSavedGroup(id,revision) {
    if (!ready() || !groupId(id) || !revisionId(revision)) return false;
    const cid = conversation(),start = generation;
    try {
      const data = await api('get',{group_id:id},() => privateScope(cid) && generation === start);
      const group = publicGroup(data.group,cid);
      if (!group?.available || group.id !== id || group.revision !== revision) throw new Error('The reviewed source snapshot is unavailable with current access.');
      return openReview(group);
    } catch (error) { if (privateScope(cid) && error.name !== 'AbortError') notice(errorText(error));return false; }
  }
  function bindMessage(element,value) {
    if (!element) return;
    element._vp3ChatSources = value || null;
    let host = element.querySelector('[data-chat-source-group]');const group = publicGroup(value,Number(element.dataset.chatConversationId || conversation()));
    if (!group) { host?.remove();return; }
    if (!host) { host = node('section',undefined,'vp3-source-history');host.dataset.chatSourceGroup = group.id;(element.querySelector('.message-body') || element).append(host); }
    host.replaceChildren();host.dataset.chatSourceGroup = group.id;
    const messageBody = element.querySelector('.message-text');
    if (!group.available) {
      if (messageBody) messageBody.hidden = true;host.append(node('p','The sources for this request are no longer available.'));
      if (selected?.group.id === group.id && selected.group.available) {
        selected.group = {...group,revision:selected.group.revision};selected.error = 'Source access changed. Review or remove this group.';renderStrip();
      }
      return;
    }
    if (messageBody) messageBody.hidden = false;
    const content = element.dataset.chatMessageRole === 'assistant' ? node('details',undefined,'vp3-source-history-details') : host;
    if (content !== host) { const toggle = node('summary','Sources · ' + summary(group.sources));content.append(toggle);host.append(content); }
    else host.append(node('strong','Sources · ' + summary(group.sources)));
    const chips = node('div',undefined,'vp3-source-chips');
    for (const source of group.sources) { const view = button(source.label + ' · ' + source.title,'citation');view.title = coverage(source);
      view.addEventListener('click',() => openReview(group,source.label));chips.append(view); }
    content.append(chips);
    const reuse = button('Use these sources','reuse');reuse.addEventListener('click',() => {
      if (!ready() || window.VP3ImageComposer?.hasSelection?.() || runtime()?.hasGmailCaptureDraft?.()) { notice('Finish the current attachment before reusing these sources.');return; }
      if (selected?.group.id === group.id && selected.group.revision === group.revision) remember();
      else save({group_id:group.id,revision:group.revision});clear(false);void restore();
    });content.append(reuse);
    const body = element.querySelector('.message-text');if (!body) return;
    const labels = new Set(group.sources.map(source => source.label));
    const walker = document.createTreeWalker(body,NodeFilter.SHOW_TEXT,{acceptNode:text => text.parentElement?.closest('a,button,code,pre,script,style') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT});
    const texts = [];while(walker.nextNode())texts.push(walker.currentNode);
    for (const text of texts) {
      const pattern = /\[(S[1-9]\d?)\]/g;let match,offset = 0;const fragment = document.createDocumentFragment();let replaced = false;
      while ((match = pattern.exec(text.data))) {
        if (!labels.has(match[1])) continue;
        fragment.append(document.createTextNode(text.data.slice(offset,match.index)));
        const cite = button(match[1],'inline-citation');cite.className = 'vp3-source-citation';cite.setAttribute('aria-label','View source ' + match[1]);
        const label = match[1];cite.addEventListener('click',() => openReview(group,label));fragment.append(cite);offset = pattern.lastIndex;replaced = true;
      }
      if (replaced) { fragment.append(document.createTextNode(text.data.slice(offset)));text.replaceWith(fragment); }
    }
  }
  function changed(event) {
    if (destination && event?.detail?.initialRestore !== true) destination.opened = true;
    closeMenu();close(active,'stale');for (const controller of requests) controller.abort();clear(false);
    for (const host of thread.querySelectorAll('[data-chat-source-group]')) host.remove();
  }
  for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context','pagehide']) window.addEventListener(event,changed);
  window.addEventListener('vp3:github-access-changed',event => { if (event.detail?.origin === 'sources') return;githubAuthority++;withdrawGitHubSources(active,false);
    if (active && (active.kind === 'github' || active.previewKind === 'github_pr' || active.reviewGroup?.sources.some(source => source.kind === 'github_pr'))) close(active,'stale');
    else if (active) syncFooter(active); });
  window.addEventListener('vp3:chat-context-ready',() => { void restore().then(openDestination); });
  window.addEventListener('vp3:chat-history-updated',() => { void restore(); });
  window.addEventListener('vp3:chat-sources-command',event => {
    const {kind,query} = event.detail || {};if (!['capture','emails','github'].includes(kind)) return;
    const bound = runtime()?.mediaCommandContext?.();if (bound) open(kind,bound,{query});
  });
  window.VP3ChatSources = Object.freeze({version:1,open,requestContext,validateResponse,consume,failed,bindMessage,
    hasSelection:() => Boolean(selected || restoring),clear:() => clear(),restore:() => restore(),openReview,openSavedGroup});

  const commands = [
    {kind:'capture',title:'Annotated passages and saved captures'},
    {kind:'emails',title:'Search and select emails to analyze'},
    {kind:'github',title:'Review PRs together or save background watches'},
    {kind:'images',title:'Choose photos as image references'},
    {kind:'marketing',title:'Open your marketing plans'},
    {kind:'product',title:'Prepare a new product draft'},
  ];
  const menu = node('div',undefined,'vp3-command-menu');menu.id = 'vp3ChatCommands';menu.hidden = true;
  menu.setAttribute('role','listbox');menu.setAttribute('aria-label','Chat commands');shell.append(menu);
  const launcher = button('/','commands');launcher.className = 'vp3-command-launcher';launcher.setAttribute('aria-label','Choose a Chat command');
  launcher.setAttribute('aria-controls',menu.id);launcher.setAttribute('aria-expanded','false');form.insertBefore(launcher,input);
  let menuManual = false, menuIndex = 0, visibleCommands = [];
  function closeMenu() { menu.hidden = true;input.removeAttribute('aria-activedescendant');input.setAttribute('aria-expanded','false');launcher.setAttribute('aria-expanded','false'); }
  function chooseCommand(command) {
    const consumeDraft = !menuManual && /^\s*\/[a-z]*\s*$/i.test(input.value);
    closeMenu();window.dispatchEvent(new CustomEvent('vp3:chat-command-open',{detail:{kind:command.kind,query:'',consumeDraft}}));
  }
  function showMenu(manual = false) {
    if (!identity() || input.disabled || runtime()?.isBusy?.() || runtime()?.hasInitiativeReply?.()
      || runtime()?.hasGmailCaptureDraft?.() || window.VP3ParticipantContinuity?.selectedContext?.()) { closeMenu();return; }
    const match = /^\s*\/([a-z]*)$/i.exec(input.value);
    if (!manual && !match) { closeMenu();return; }
    menuManual = manual;visibleCommands = commands.filter(command => manual || command.kind.startsWith(match[1].toLowerCase()));
    if (!visibleCommands.length) { closeMenu();return; }
    menuIndex = Math.min(menuIndex,visibleCommands.length-1);menu.replaceChildren();
    const title = node('div','Choose a command','vp3-command-menu-title');title.setAttribute('role','presentation');menu.append(title);
    visibleCommands.forEach((command,index) => {
      const option = button(undefined,'command');option.className = 'vp3-command-option';option.id = 'vp3ChatCommand-' + command.kind;
      option.setAttribute('role','option');option.setAttribute('aria-selected',String(index === menuIndex));
      option.append(node('strong','/' + command.kind),node('span',command.title));option.addEventListener('click',() => chooseCommand(command));menu.append(option);
    });
    menu.hidden = false;input.setAttribute('aria-controls',menu.id);input.setAttribute('aria-expanded','true');input.setAttribute('aria-activedescendant','vp3ChatCommand-' + visibleCommands[menuIndex].kind);launcher.setAttribute('aria-expanded','true');
  }
  launcher.addEventListener('click',() => { if (!menu.hidden) closeMenu();else { menuIndex = 0;showMenu(true); } });
  input.addEventListener('input',() => {
    if (selected?.labelReviewText && selected.labelReviewText !== input.value.trim()) { selected.labelReviewText = '';remember();renderStrip(); }
    menuIndex = 0;showMenu();
  });
  input.addEventListener('keydown',event => {
    if (menu.hidden) return;
    if (event.key === 'Escape') { event.preventDefault();event.stopImmediatePropagation();closeMenu();return; }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();event.stopImmediatePropagation();menuIndex = (menuIndex + (event.key === 'ArrowDown' ? 1 : visibleCommands.length - 1)) % visibleCommands.length;showMenu(menuManual);return;
    }
    if (event.key === 'Tab' && !event.shiftKey && !menuManual) {
      event.preventDefault();event.stopImmediatePropagation();input.value = '/' + visibleCommands[menuIndex].kind + ' ';closeMenu();input.dispatchEvent(new Event('input',{bubbles:true}));return;
    }
    if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault();event.stopImmediatePropagation();chooseCommand(visibleCommands[menuIndex]); }
  },true);
  document.addEventListener('pointerdown',event => { if (!menu.contains(event.target) && event.target !== launcher && event.target !== input) closeMenu(); });
  for (const element of thread.querySelectorAll('[data-chat-message-id]')) if (element._vp3ChatSources) bindMessage(element,element._vp3ChatSources);
  void restore().then(openDestination);
})();
