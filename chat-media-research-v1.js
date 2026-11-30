(() => {
  'use strict';
  if (window.VP3MediaResearchV1) return;
  const cfg = window.VP3_MEDIA_RESEARCH_V1;
  const thread = document.getElementById('chatThread');
  const owner = Number(cfg?.ownerKey), agent = cfg?.agentId;
  const binding = cfg?.workingAttentionBinding;
  if (!thread || !Number.isSafeInteger(owner) || owner < 1 || !Number.isSafeInteger(agent) || agent < 0
    || typeof cfg?.csrfToken !== 'string' || !cfg.csrfToken || typeof binding !== 'string' || !binding) return;
  const localEndpoint = (value, suffix) => {
    try {
      const url = new URL(value, location.href);
      return url.origin === location.origin && url.pathname.endsWith(suffix) && !url.username && !url.password
        && !url.search && !url.hash ? url : null;
    } catch (_) { return null; }
  };
  const endpoint = localEndpoint(cfg.endpoint, '/api/media-research-v1.php');
  const reminderEndpoint = localEndpoint(cfg.reminderEndpoint, '/api/media-research-reminder-v1.php');
  if (!endpoint) return;
  const continuity = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const copy = value => JSON.parse(JSON.stringify(value));
  const hex = (value, length) => typeof value === 'string' && new RegExp('^[a-f0-9]{'+length+'}$').test(value);
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const text = (value, limit) => typeof value === 'string' && value.trim() && Array.from(value).length <= limit;
  const node = (tag, content = '', className = '') => {
    const element = document.createElement(tag);
    if (content) element.textContent = content;
    if (className) element.className = className;
    return element;
  };
  const button = (label, action, data = '') => {
    const element = node('button', label);
    element.type = 'button';
    if (data) element.dataset[data] = '';
    element.addEventListener('click', action);
    return element;
  };
  function reference(value) {
    if (value?.kind === 'initiative' && positive(value.run_id)) return {kind:'initiative', run_id:value.run_id};
    if (value?.kind === 'chat' && positive(value.message_id)) return {kind:'chat', message_id:value.message_id};
    if (value?.kind === 'reminder' && positive(value.reminder_id)) return {kind:'reminder', reminder_id:value.reminder_id};
    if (value?.kind === 'saved' && hex(value.id, 32)) return {kind:'saved', id:value.id};
    return null;
  }
  const referenceKey = value => JSON.stringify(reference(value));
  let generation = 0, active = null, suspended = false, opening = 0, interaction = 0;
  for (const event of ['pointerdown','keydown','wheel','touchstart']) {
    window.addEventListener(event, () => { interaction++; }, {capture:true, passive:true});
  }
  const attached = new WeakSet();
  function ownerContext() {
    const chat = window.STONEFELLOW_CHAT, live = continuity();
    return !suspended && String(window.VP3_MEDIA_RESEARCH_V1?.ownerKey) === String(owner)
      && window.VP3_MEDIA_RESEARCH_V1?.agentId === agent && window.VP3_MEDIA_RESEARCH_V1?.csrfToken === cfg.csrfToken
      && Number(chat?.userId) === owner && Number(chat?.agentId || 0) === agent
      && chat?.workingAttentionBinding === binding && live?.agentId?.() === agent
      && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function allowed() {
    return ownerContext() && continuity()?.isReady?.() === true && !continuity()?.isRestoring?.();
  }
  function current(session) {
    return active === session && session?.generation === generation && allowed()
      && continuity()?.conversationId?.() === session.cid && thread.dataset.view === 'research';
  }
  function responseCurrent(session) {
    if (current(session)) return true;
    if (active === session) clear();
    return false;
  }
  function scoped(value, session) {
    return value?.protocol === 'vp3_media_research_v1' && value.owner_user_id === owner
      && value.agent_id === agent && value.conversation_id === session.cid;
  }
  function sources(value, kind) {
    if (!Array.isArray(value) || value.length > 6) return null;
    const result = [], seen = new Set();
    for (const source of value) {
      if (!source || typeof source.source !== 'string'
        || !new RegExp('^'+kind+'-web:[a-f0-9]{64}$').test(source.source)
        || !['page_excerpt','search_match'].includes(source.coverage) || !text(source.title, 500)) continue;
      let url;
      try { url = new URL(source.url); } catch (_) { continue; }
      if (url.protocol !== 'https:' || url.username || url.password || seen.has(url.href)) continue;
      seen.add(url.href);
      result.push({source:source.source, title:source.title, url:url.href, coverage:source.coverage});
    }
    return result;
  }
  const sectionTitles = {news:'News and releases',shows:'Upcoming shows',merch:'Merchandise',videos:'Performance videos',topic:'Public findings'};
  const stepTitles = {
    news:'Read the release or news details at the source.',
    shows:'Check current dates, venue and ticket availability at the source.',
    merch:'Check the seller, current stock and price before buying.',
    videos:'Open the source to review the performance or video.',
    topic:'Review the source details and confirm anything time-sensitive.'
  };
  function brief(value, safeSources) {
    const raw = value.brief;
    if (!raw || raw.version !== 1 || raw.subject !== value.title || raw.checked_at !== value.checked_at || raw.focus !== value.focus
      || !['overview','news','shows','merch','videos','topic'].includes(raw.focus)
      || value.kind === 'topic' && raw.focus !== 'topic' || value.kind === 'artist' && raw.focus === 'topic'
      || !Array.isArray(raw.sections) || !Array.isArray(raw.next_steps) || raw.next_steps.length > 4
      || !Array.isArray(raw.limitations) || raw.limitations.length > 4 || raw.limitations.some(item => !text(item,500))) return null;
    const keys = raw.focus === 'overview' ? ['news','shows','merch','videos'] : [raw.focus];
    if (raw.sections.length !== keys.length) return null;
    const byId = new Map(safeSources.map(source => [source.source,source]));
    const sections = [], expectedSteps = [];
    for (const [index, section] of raw.sections.entries()) {
      if (!section || section.key !== keys[index] || section.title !== sectionTitles[section.key]
        || !Array.isArray(section.source_ids) || section.source_ids.length > 6
        || new Set(section.source_ids).size !== section.source_ids.length || section.source_ids.some(id => !byId.has(id))
        || !Array.isArray(section.findings) || section.findings.length > 4) return null;
      const hasPages = section.source_ids.some(id => byId.get(id).coverage === 'page_excerpt');
      if (section.source_ids.length ? section.coverage !== (hasPages ? 'page_excerpt' : 'search_match')
        : !['no_matches','unavailable'].includes(section.coverage)) return null;
      for (const finding of section.findings) {
        const source = byId.get(finding?.source);
        if (!source || !section.source_ids.includes(finding.source) || source.coverage !== 'page_excerpt'
          || !text(finding.quote,220) || Array.from(finding.quote).length < 12 || /https?:\/\/|[<>\r\n]/i.test(finding.quote)
          || !value.body.includes('“'+finding.quote+'” — '+source.title)) return null;
      }
      if (section.source_ids.length) expectedSteps.push({label:stepTitles[section.key],source:section.source_ids[0]});
      sections.push(copy(section));
    }
    if (raw.next_steps.length !== expectedSteps.length || raw.next_steps.some((step,index) =>
      step?.source !== expectedSteps[index].source || step.label !== expectedSteps[index].label)) return null;
    return {sections, nextSteps:expectedSteps, limitations:copy(raw.limitations)};
  }
  function entry(value, session) {
    if (!scoped(value, session) || !reference(value.reference) || !hex(value.result_hash, 64)
      || !['artist','topic'].includes(value.kind) || !text(value.title, 240) || !text(value.body, 50000)
      || !['read_complete','no_matches'].includes(value.status)
      || !['private','pending','delivered','chat'].includes(value.delivery)
      || typeof value.checked_at !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(value.checked_at)
      || !Number.isFinite(Date.parse(value.checked_at)) || !positive(value.origin?.conversation_id)
      || value.origin.message_id !== null && !positive(value.origin.message_id)
      || !Number.isSafeInteger(value.saved?.revision) || value.saved.revision < 0
      || typeof value.saved.saved !== 'boolean' || value.saved.id !== null && !hex(value.saved.id, 32)
      || value.saved.saved && !hex(value.saved.id, 32)
      || typeof value.capabilities?.save !== 'boolean' || typeof value.capabilities.followup !== 'boolean') return null;
    const safeSources = sources(value.sources, value.kind);
    if (!safeSources || (value.status === 'read_complete') !== (safeSources.length > 0)
      || value.status === 'no_matches' && value.sources.length) return null;
    return {...copy(value), focus:text(value.focus,1200) ? value.focus : '', reference:reference(value.reference), safeSources,
      normalizedBrief:brief(value,safeSources)};
  }
  const panel = node('section', '', 'vp3-media-research');
  panel.dataset.mediaResearchLibrary = '';
  panel.dataset.chatView = 'research';
  panel.hidden = true;
  panel.setAttribute('aria-labelledby', 'vp3MediaResearchTitle');
  const header = node('header', '', 'vp3-media-research-header');
  const headerCopy = node('div');
  const title = node('h2', 'Research library');
  title.id = 'vp3MediaResearchTitle'; title.tabIndex = -1;
  headerCopy.append(node('small', 'MEDIA · PUBLIC RESEARCH'), title,
    node('p', 'Artist and topic briefs from your private Chats. Save a finding or choose when to revisit it.'));
  const headerActions = node('div', '', 'vp3-media-research-actions');
  const refresh = button('Refresh', () => reload(), 'researchRefresh');
  const back = button('Back to Chat', () => leave());
  headerActions.append(refresh, back); header.append(headerCopy, headerActions);
  const notice = node('p', '', 'vp3-media-research-notice');
  notice.setAttribute('role', 'status'); notice.setAttribute('aria-live', 'polite');
  const recovery = node('div', '', 'vp3-media-research-actions');
  const browse = node('section', '', 'vp3-media-research-browse');
  const tabs = node('div', '', 'vp3-media-research-tabs');
  tabs.setAttribute('role', 'group'); tabs.setAttribute('aria-label', 'Research view');
  const viewButtons = new Map();
  for (const [key, label] of [['recent','Recent'],['saved','Saved']]) {
    const control = button(label, () => selectView(key));
    control.dataset.researchView = key; control.setAttribute('aria-pressed', 'false');
    viewButtons.set(key, control); tabs.append(control);
  }
  const searchForm = node('form', '', 'vp3-media-research-search');
  const searchLabel = node('label', 'Search research');
  const search = node('input');
  search.type = 'search'; search.maxLength = 120; search.autocomplete = 'off'; search.dataset.researchSearch = '';
  search.placeholder = 'Artist, topic or finding'; searchLabel.append(search);
  const searchButton = node('button', 'Search'); searchButton.type = 'submit';
  const clearSearch = button('Clear', () => { search.value = ''; startSearch(); });
  searchForm.append(searchLabel, searchButton, clearSearch);
  searchForm.addEventListener('submit', event => { event.preventDefault(); startSearch(); });
  const list = node('div', '', 'vp3-media-research-list'); list.dataset.researchResults = '';
  const paging = node('div', '', 'vp3-media-research-paging');
  const previous = button('Previous', () => page(-1));
  const pageLabel = node('span');
  const next = button('Next', () => page(1));
  paging.append(previous, pageLabel, next);
  browse.append(tabs, searchForm, list, paging);
  const reader = node('article', '', 'vp3-media-research-reader');
  reader.dataset.researchReader = ''; reader.hidden = true;
  panel.append(header, notice, recovery, browse, reader); thread.append(panel);

  function display(message, retry = null) {
    notice.textContent = message;
    recovery.replaceChildren();
    if (retry) recovery.append(button('Retry', retry, 'researchRetry'));
  }
  function busy(session, value) {
    if (!current(session)) return;
    session.busy = value;
    panel.setAttribute('aria-busy', String(value));
    refresh.disabled = value || Boolean(session.pending);
    previous.disabled = value || session.page === 0;
    next.disabled = value || !session.nextCursor;
    searchButton.disabled = value; clearSearch.disabled = value;
    for (const control of viewButtons.values()) control.disabled = value;
    for (const control of reader.querySelectorAll('button')) control.disabled = value;
    for (const control of reader.querySelectorAll('input')) control.disabled = value;
  }
  function clear() {
    opening++; generation++;
    if (active) for (const controller of active.requests) controller.abort();
    active = null;
    list.replaceChildren(); reader.replaceChildren(); recovery.replaceChildren(); notice.textContent = '';
    reader.hidden = true; panel.hidden = true; panel.removeAttribute('aria-busy');
    search.value = ''; pageLabel.textContent = '';
  }
  function leave() {
    clear();
    if (thread.dataset.view === 'research') continuity()?.showChatView?.();
    document.getElementById('chatInput')?.focus({preventScroll:true});
  }
  function errorMessage(error) {
    if ([401,403,404,410].includes(error?.status)) return 'This research is no longer available in your current private Chat.';
    if (error?.status === 419) return 'Your session changed. Refresh the page before opening research again.';
    if (error?.status === 409) return 'This finding or saved state changed. Refresh before making another change.';
    return 'The research service could not be reached. Try again.';
  }
  async function request(session, input, url = endpoint) {
    const controller = new AbortController(); session.requests.add(controller);
    const timeout = setTimeout(() => controller.abort(), 12000);
    try {
      const response = await fetch(url, {method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error',
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':binding}, signal:controller.signal,
        body:JSON.stringify({csrf_token:cfg.csrfToken, agent_id:agent, conversation_id:session.cid, ...input})});
      const data = await response.json();
      if (!response.ok || data?.ok !== true) throw Object.assign(new Error('Research request failed.'), {status:response.status});
      return data;
    } finally { clearTimeout(timeout); session.requests.delete(controller); }
  }
  async function begin() {
    if (!allowed()) {
      if (ownerContext()) continuity()?.showTurnNotice?.(
        'Research library reopens saved artist and topic reports. It will be available when Chat connects.',
        {preserveRecovery:true});
      return null;
    }
    if (continuity()?.isBusy?.()) return null;
    if (current(active) && active.pending) {
      if (!active.busy) display('Your earlier request is not confirmed yet. Retry it before opening another result.', () => { void sendPending(active); });
      return null;
    }
    const token = ++opening;
    let cid = continuity().conversationId();
    if (!positive(cid)) {
      continuity()?.showChatView?.();
      try { cid = await continuity()?.ensureConversation?.(); } catch (_) { cid = 0; }
      if (token !== opening || !allowed() || !positive(cid)) {
        if (token === opening) continuity()?.showTurnNotice?.('Open a private Chat before using Research library. Your draft is kept.');
        return null;
      }
    }
    clear();
    const session = {generation, cid, requests:new Set(), view:'recent', query:'', cursors:[null], page:0,
      nextCursor:null, items:[], selection:null, pending:null, busy:false, readSerial:0};
    active = session;
    continuity()?.showResearchCanvasView?.();
    panel.hidden = thread.dataset.view !== 'research';
    if (!current(session)) { clear(); return null; }
    thread.scrollTo?.({top:0, behavior:'instant'}); title.focus({preventScroll:true});
    return session;
  }
  function renderList(session) {
    if (!current(session)) return;
    browse.hidden = false; reader.hidden = true; reader.replaceChildren();
    session.selection = null;
    for (const [key, control] of viewButtons) control.setAttribute('aria-pressed', String(key === session.view));
    list.replaceChildren();
    for (const value of session.items) {
      const item = node('article', '', 'vp3-media-research-entry'); item.dataset.researchEntry = '';
      const heading = node('h3', value.title);
      const details = node('p', (value.kind === 'artist' ? 'Artist research' : 'Topic research')+' · '+formattedDate(value.checked_at));
      const excerpt = node('p', value.body.slice(0, 220));
      const coverage = node('p', coverageLabel(value), 'vp3-media-research-meta');
      const actions = node('div', '', 'vp3-media-research-actions');
      actions.append(button('Open result', () => { void readResult(session, value.reference, value.result_hash); }, 'researchOpenResult'));
      if (value.saved.saved) actions.append(node('span', 'Saved', 'vp3-media-research-badge'));
      item.append(heading, details, excerpt, coverage, actions); list.append(item);
    }
    if (!session.items.length) list.append(node('p', session.query ? 'No matching research in this view.'
      : session.view === 'saved' ? 'Nothing saved yet. Open a result and choose Save for later.'
        : 'No earlier artist or topic research is available yet. Ask your Agent to research an artist or topic.'));
    pageLabel.textContent = 'Page '+(session.page+1);
    busy(session, false);
  }
  async function loadList(session) {
    if (!current(session) || session.pending) return;
    const serial = ++session.readSerial;
    session.selection = null; session.items = [];
    reader.replaceChildren(); reader.hidden = true; browse.hidden = false; list.replaceChildren();
    busy(session, true); display('Checking your research…');
    try {
      const data = await request(session, {action:'list', view:session.view, query:session.query,
        cursor:session.cursors[session.page], limit:10});
      if (!responseCurrent(session) || session.readSerial !== serial) return;
      const library = data.library;
      if (!scoped(library, session) || library.view !== session.view || library.query !== session.query || !Array.isArray(library.items)
        || library.items.length > 20 || library.next_cursor !== null && !text(library.next_cursor, 4096)) {
        throw Object.assign(new Error('Invalid research response.'), {status:403});
      }
      const items = library.items.map(value => entry(value, session));
      if (items.some(value => !value)) throw Object.assign(new Error('Invalid research result.'), {status:403});
      session.items = items; session.nextCursor = library.next_cursor;
      renderList(session); display('');
    } catch (error) {
      if (!responseCurrent(session) || session.readSerial !== serial) return;
      session.items = []; session.nextCursor = null;
      display(errorMessage(error), () => { void loadList(session); });
    } finally { if (current(session) && session.readSerial === serial) busy(session, false); }
  }
  function selectView(view) {
    const session = active;
    if (!current(session) || session.busy || session.pending) return;
    session.view = view; session.cursors = [null]; session.page = 0; session.nextCursor = null;
    void loadList(session);
  }
  function startSearch() {
    const session = active;
    if (!current(session) || session.busy || session.pending) return;
    session.query = Array.from(search.value.trim()).slice(0,120).join(''); session.cursors = [null]; session.page = 0; session.nextCursor = null;
    void loadList(session);
  }
  function page(direction) {
    const session = active;
    if (!current(session) || session.busy || session.pending || direction < 0 && !session.page
      || direction > 0 && !session.nextCursor) return;
    if (direction > 0) session.cursors[session.page+1] = session.nextCursor;
    session.page += direction; void loadList(session);
  }
  const formattedDate = value => new Intl.DateTimeFormat(undefined, {dateStyle:'medium', timeStyle:'short'}).format(new Date(value));
  function coverageLabel(value) {
    const read = value.safeSources.filter(source => source.coverage === 'page_excerpt').length;
    const leads = value.safeSources.length - read;
    return value.status === 'no_matches' ? 'No eligible public sources were found.'
      : read+' page excerpt'+(read === 1 ? '' : 's')+' · '+leads+' search lead'+(leads === 1 ? '' : 's');
  }
  function sourceLink(source, label = source.title) {
    const link = node('a', label); link.href = source.url; link.target = '_blank'; link.rel = 'noopener noreferrer';
    return link;
  }
  function artistUrl(value) {
    if (typeof value !== 'string' || !value || value.length > 2048) return '';
    try {
      const url = new URL(value, location.href);
      return ['https:','http:'].includes(url.protocol) && url.origin === location.origin && !url.username && !url.password
        ? url.href : '';
    } catch (_) { return ''; }
  }
  function followupValue(value, session, selected, intent) {
    if (!scoped(value, session) || referenceKey(value.reference) !== referenceKey(selected.reference)
      || value.result_hash !== selected.result_hash || value.kind !== selected.kind || value.title !== selected.title
      || value.checked_at !== selected.checked_at || value.intent !== intent || !['ask','videos','artist'].includes(intent)
      || intent === 'artist' && selected.kind !== 'artist' || typeof value.reason !== 'string' || value.reason.length > 1200
      || !Array.isArray(value.videos) || value.videos.length > 6) return null;
    if (value.mode === 'draft') {
      return text(value.prompt,8000) && value.prompt.length <= 8000 && value.artist === null
        && value.videos.length === 0 && value.video_expires_at === null ? copy(value) : null;
    }
    if (value.mode === 'artist') {
      return intent === 'artist' && value.prompt === null && value.videos.length === 0 && value.video_expires_at === null
        && positive(value.artist?.workspace_id) && positive(value.artist?.artist_user_id) && text(value.artist?.title,240)
        && artistUrl(value.artist.url) ? {...copy(value), artist:{...copy(value.artist),url:artistUrl(value.artist.url)}} : null;
    }
    if (value.mode !== 'videos' || intent !== 'videos' || value.prompt !== null || value.artist !== null || !value.videos.length
      || typeof value.video_expires_at !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?Z$/.test(value.video_expires_at)
      || !Number.isFinite(Date.parse(value.video_expires_at)) || Date.parse(value.video_expires_at) <= Date.now()) return null;
    const seen = new Set();
    for (const video of value.videos) {
      if (!video || typeof video.video_id !== 'string' || !/^[A-Za-z0-9_-]{11}$/.test(video.video_id)
        || video.url !== 'https://www.youtube.com/watch?v=' + video.video_id || seen.has(video.video_id)
        || !text(video.title,500) || typeof video.channel_title !== 'string' || video.channel_title.length > 300) return null;
      seen.add(video.video_id);
    }
    return copy(value);
  }
  function revealFollowup(session, area, observedInteraction) {
    if (!current(session) || observedInteraction !== interaction || !area.isConnected) return;
    const focus = document.activeElement;
    if (focus && focus !== document.body && !reader.contains?.(focus)) return;
    area.querySelector('h4')?.focus({preventScroll:true});
    area.scrollIntoView?.({block:'nearest',behavior:'auto'});
  }
  function renderFollowup(session, selected, value, area, stagingBlocked) {
    if (!current(session) || session.selection !== selected || !area.isConnected) return;
    area.replaceChildren(); area.hidden = false;
    const heading = node('h4', value.mode === 'videos' ? 'Prepared videos' : value.mode === 'artist' ? 'Artist profile' : 'Proposed question');
    heading.tabIndex = -1;
    area.append(heading, node('p', 'Based on research checked '+formattedDate(value.checked_at)+'.', 'vp3-media-research-meta'));
    if (value.reason) area.append(node('p', value.reason));
    if (value.mode === 'draft') {
      if (stagingBlocked) area.append(node('p', 'Your Chat draft is kept. When Chat is ready and the composer is empty, add this question.'));
      const draft = node('div', value.prompt, 'vp3-media-research-followup-draft'); draft.dataset.researchFollowupDraft = '';
      const actions = node('div', '', 'vp3-media-research-actions');
      const label = value.intent === 'videos' ? 'Find videos in Chat' : value.intent === 'artist' ? 'Explore in Chat' : 'Add question to Chat';
      actions.append(button(label, () => { if (session.selection === selected) void followup(session, value.intent, true); }, 'researchFollowupUse'));
      area.append(draft, actions, node('p', 'Review the question in Chat, then choose Send.', 'vp3-media-research-meta'));
      return;
    }
    const guardedLink = (label, href, marker) => {
      const link = sourceLink({url:href}, label); link.dataset[marker] = '';
      link.addEventListener('click', event => {
        if (!current(session) || session.selection !== selected || session.busy || session.pending) { event.preventDefault(); return; }
        if (value.mode === 'videos' && Date.parse(value.video_expires_at) <= Date.now()) {
          event.preventDefault(); area.replaceChildren(node('p', 'These prepared video links expired. Check their current availability again.'),
            button('Check videos again', () => { void followup(session, 'videos'); }, 'researchFollowupRefresh'));
        }
      });
      return link;
    };
    if (value.mode === 'artist') {
      area.append(node('p', value.artist.title), guardedLink('Open artist profile', value.artist.url, 'researchArtistLink'));
    } else {
      area.append(node('p', 'Prepared links available until '+formattedDate(value.video_expires_at)+'.', 'vp3-media-research-meta'));
      const list = node('ul', '', 'vp3-media-research-videos');
      for (const video of value.videos) {
        const item = node('li'); item.append(guardedLink(video.title, video.url, 'researchVideoLink'));
        if (video.channel_title) item.append(node('p', video.channel_title, 'vp3-media-research-meta'));
        list.append(item);
      }
      area.append(list);
    }
  }
  async function followup(session, intent, stage = false) {
    const selected = session.selection, area = session.followupArea;
    if (!current(session) || session.busy || session.pending || !selected || !area?.isConnected
      || !['ask','videos','artist'].includes(intent) || intent === 'artist' && selected.kind !== 'artist') return;
    const serial = ++session.readSerial, observedInteraction = interaction;
    area.replaceChildren(); area.hidden = true;
    busy(session, true); display('Checking this research and its current sources…');
    try {
      const data = await request(session, {action:'followup',reference:selected.reference,result_hash:selected.result_hash,intent});
      if (!responseCurrent(session) || session.readSerial !== serial || session.selection !== selected) return;
      const value = followupValue(data.followup, session, selected, intent);
      if (!value) throw Object.assign(new Error('Research follow-up changed.'), {status:403});
      if (value.mode === 'draft' && stage && observedInteraction === interaction
        && continuity()?.stageSpecialistPrompt?.(value.prompt, session.cid) === true) {
        if (active === session) clear();
        continuity()?.showTurnNotice?.('Review the research question in Chat, then choose Send.');
        return;
      }
      renderFollowup(session, selected, value, area, stage); display('');
      revealFollowup(session, area, observedInteraction);
    } catch (error) {
      if (!responseCurrent(session) || session.readSerial !== serial || session.selection !== selected) return;
      if ([401,403,404,409,410,419].includes(error?.status)) {
        session.selection = null; reader.replaceChildren(); reader.hidden = true; display(errorMessage(error));
      } else {
        display(errorMessage(error), () => { void followup(session, intent, stage); });
      }
    } finally { if (current(session) && session.readSerial === serial) busy(session, false); }
  }
  function renderBrief(value) {
    const content = node('div', '', 'vp3-media-research-brief'); content.dataset.researchBrief = '';
    const byId = new Map(value.safeSources.map(source => [source.source,source]));
    const coverage = {
      page_excerpt:'Page excerpt checked',
      search_match:'Search leads only · Page contents were not verified.',
      no_matches:'No eligible public sources were found for this area.',
      unavailable:'Search was unavailable for this area.'
    };
    for (const section of value.normalizedBrief.sections) {
      const block = node('section'); block.dataset.researchSection = section.key;
      block.append(node('h4', section.title), node('p', coverage[section.coverage], 'vp3-media-research-meta'));
      const quoted = new Set();
      for (const finding of section.findings) {
        const source = byId.get(finding.source), quote = node('blockquote');
        quote.append(node('p', finding.quote), sourceLink(source, source.title+' · Page excerpt'));
        quoted.add(finding.source); block.append(quote);
      }
      if (!section.findings.length && section.coverage === 'page_excerpt') {
        block.append(node('p', 'A public page was read. No source quote is available in this brief; open a source to review the details.'));
      }
      const remaining = section.source_ids.filter(id => !quoted.has(id));
      if (remaining.length) {
        const links = node('ul');
        for (const id of remaining) {
          const source = byId.get(id), item = node('li');
          item.append(sourceLink(source, source.title+' · '+(source.coverage === 'page_excerpt' ? 'Page excerpt' : 'Search lead')));
          links.append(item);
        }
        block.append(links);
      }
      content.append(block);
    }
    if (value.normalizedBrief.nextSteps.length) {
      const steps = node('ul'); steps.dataset.researchNextSteps = '';
      content.append(node('h4', 'Next steps'));
      for (const step of value.normalizedBrief.nextSteps) {
        const item = node('li'); item.append(sourceLink(byId.get(step.source),step.label)); steps.append(item);
      }
      content.append(steps);
    }
    for (const limitation of value.normalizedBrief.limitations) content.append(node('p', limitation, 'vp3-media-research-meta'));
    return content;
  }
  function renderReader(session, value) {
    if (!current(session)) return;
    session.selection = value; session.items = []; list.replaceChildren(); browse.hidden = true; reader.hidden = false; reader.replaceChildren();
    const backToResults = button('Back to results', () => { if (!session.pending) void loadList(session); });
    const heading = node('h3', value.title); heading.tabIndex = -1;
    const when = node('time', formattedDate(value.checked_at)); when.dateTime = value.checked_at;
    const details = node('p', 'Checked '); details.append(when);
    const delivery = value.delivery === 'private' || value.delivery === 'pending' ? 'Ready · private result'
      : value.delivery === 'delivered' ? 'Reported in Chat' : 'Chat research result';
    const sourceContext = value.origin.conversation_id === session.cid ? 'From this Chat' : 'From another private Chat';
    const body = value.normalizedBrief ? renderBrief(value) : node('div', value.body, 'vp3-media-research-body');
    body.dataset.researchBody = '';
    reader.append(backToResults, heading, details, node('p', delivery+' · '+sourceContext, 'vp3-media-research-meta'));
    const followupActions = node('div', '', 'vp3-media-research-actions vp3-media-research-followup-actions');
    const openFollowup = (intent, stage = false) => { if (session.selection === value) void followup(session, intent, stage); };
    followupActions.append(button('Ask a follow-up', () => openFollowup('ask', true), 'researchAsk'),
      button('Show videos', () => openFollowup('videos'), 'researchVideos'));
    if (value.kind === 'artist') followupActions.append(button('Explore artist', () => openFollowup('artist'), 'researchArtist'));
    const followupArea = node('section', '', 'vp3-media-research-followup'); followupArea.dataset.researchFollowup = ''; followupArea.hidden = true;
    session.followupArea = followupArea;
    reader.append(followupActions, followupArea, body);
    reader.append(node('h4', 'Sources'), node('p', coverageLabel(value), 'vp3-media-research-meta'));
    if (value.safeSources.length) {
      const links = node('ol', '', 'vp3-media-research-sources');
      for (const source of value.safeSources) {
        const item = node('li'), link = node('a', source.title+' · '+(source.coverage === 'page_excerpt' ? 'Page excerpt' : 'Search lead'));
        link.href = source.url; link.target = '_blank'; link.rel = 'noopener noreferrer'; item.append(link); links.append(item);
      }
      reader.append(links);
    }
    const actions = node('div', '', 'vp3-media-research-actions');
    if (value.capabilities.save) actions.append(button(value.saved.saved ? 'Remove from Saved' : 'Save for later',
      () => save(session), 'researchSave'));
    if (value.capabilities.followup && reminderEndpoint) actions.append(button('Remind me', () => reminderForm(session), 'researchRemind'));
    if (positive(value.origin.message_id)) actions.append(button(value.origin.conversation_id === session.cid ? 'Show in Chat' : 'Open original Chat',
      () => { void openOrigin(session); }, 'researchOrigin'));
    reader.append(actions, node('p', 'Saved items stay in this library. A reminder is scheduled only after you choose a date and time.', 'vp3-media-research-meta'));
    busy(session, false);
    if (session.pending) for (const control of reader.querySelectorAll('button')) control.disabled = true;
    heading.focus({preventScroll:true}); thread.scrollTo?.({top:0, behavior:'instant'});
  }
  async function readResult(session, selected, hash = null) {
    const ref = reference(selected);
    if (!current(session) || !ref || session.pending) return;
    const serial = ++session.readSerial;
    session.selection = null; session.items = []; list.replaceChildren(); browse.hidden = true; reader.hidden = true; reader.replaceChildren();
    busy(session, true); display('Opening the exact research result…');
    try {
      const data = await request(session, {action:'read', reference:ref});
      if (!responseCurrent(session) || session.readSerial !== serial) return;
      const value = entry(data.research, session);
      if (!value || hash && value.result_hash !== hash || ref.kind !== 'saved' && referenceKey(value.reference) !== referenceKey(ref)) {
        throw Object.assign(new Error('Research changed.'), {status:value ? 409 : 403});
      }
      renderReader(session, value); display('');
    } catch (error) {
      if (!responseCurrent(session) || session.readSerial !== serial) return;
      reader.replaceChildren(); session.selection = null;
      display(errorMessage(error), () => { void readResult(session, ref, hash); });
    } finally { if (current(session) && session.readSerial === serial) busy(session, false); }
  }
  function save(session) {
    const value = session.selection;
    if (!current(session) || session.busy || session.pending || !value?.capabilities.save) return;
    session.pending = {kind:'save', value:copy(value), input:{action:'save', reference:value.reference, result_hash:value.result_hash,
      expected_revision:value.saved.revision, request_id:crypto.randomUUID(), saved:!value.saved.saved}};
    void sendPending(session);
  }
  function reminderForm(session) {
    const value = session.selection;
    if (!current(session) || session.busy || session.pending || !value?.capabilities.followup
      || reader.querySelector('[data-research-reminder-form]')) return;
    const form = node('form', '', 'vp3-media-research-reminder'); form.dataset.researchReminderForm = '';
    const dateLabel = node('label', 'When should I remind you?');
    const date = node('input'); date.type = 'datetime-local'; date.required = true; date.step = '60';
    date.dataset.researchReminderTime = ''; dateLabel.append(date);
    const zoneLabel = node('label', 'Time zone');
    const zone = node('input'); zone.type = 'text'; zone.required = true; zone.maxLength = 80;
    zone.value = text(cfg.timezone,80) ? cfg.timezone : 'UTC'; zone.dataset.researchReminderTimezone = '';
    zone.autocomplete = 'off'; zoneLabel.append(zone);
    const explanation = node('p', 'Use an IANA time zone, such as America/New_York or UTC. This creates one reminder in your main Chat.');
    const submit = node('button', 'Schedule reminder'); submit.type = 'submit'; submit.dataset.researchReminderSubmit = '';
    const cancel = button('Cancel', () => form.remove());
    form.append(node('h4', 'Choose a reminder time'), dateLabel, zoneLabel, explanation, submit, cancel);
    form.addEventListener('submit', event => {
      event.preventDefault();
      if (!current(session) || session.busy || session.pending || session.selection !== value) return;
      let start = date.value.trim(), timezone = zone.value.trim();
      if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(start)) start += ':00';
      let validZone = false;
      try { new Intl.DateTimeFormat('en', {timeZone:timezone}).format(); validZone = Boolean(timezone); } catch (_) {}
      if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(start) || !Number.isFinite(Date.parse(start+'Z')) || !validZone) {
        display('Choose a date, time and valid IANA time zone before scheduling.'); return;
      }
      session.pending = {kind:'reminder', value:copy(value), input:{reference:value.reference, result_hash:value.result_hash,
        owner_key:String(owner), request_id:crypto.randomUUID(), start_local:start, timezone}};
      void sendPending(session);
    });
    reader.append(form); date.focus(); form.scrollIntoView?.({block:'nearest'});
  }
  async function sendPending(session) {
    const pending = session.pending;
    if (!current(session) || !pending || session.busy) return;
    busy(session, true); display(pending.kind === 'save' ? 'Updating Saved…' : 'Scheduling your reminder…');
    try {
      const data = await request(session, pending.input, pending.kind === 'save' ? endpoint : reminderEndpoint);
      if (!responseCurrent(session) || session.pending !== pending) return;
      if (pending.kind === 'save') {
        const value = entry(data.research, session);
        if (!value || value.result_hash !== pending.input.result_hash || referenceKey(value.reference) !== referenceKey(pending.input.reference)) {
          throw Object.assign(new Error('Research changed.'), {status:403});
        }
        session.pending = null; renderReader(session, value);
        display(data.replayed && value.saved.saved !== pending.input.saved
          ? 'Your earlier request was already handled. Showing the current saved state.'
          : value.saved.saved ? 'Saved for later.' : 'Removed from Saved. The original research is kept.');
      } else {
        if (!positive(data.reminder_id) || data.result_hash !== pending.input.result_hash
          || referenceKey(data.reference) !== referenceKey(pending.input.reference)
          || typeof data.start_local !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(data.start_local)
          || !Number.isFinite(Date.parse(data.start_local+'Z')) || !text(data.timezone,80)
          || data.replayed !== true && (data.start_local !== pending.input.start_local || data.timezone !== pending.input.timezone)
          || !['active','finished','cancelled'].includes(data.status) || !positive(data.revision)) {
          throw Object.assign(new Error('Invalid reminder response.'), {status:403});
        }
        session.pending = null; renderReader(session, pending.value);
        const when = data.start_local.replace('T',' ')+' · '+data.timezone;
        display(data.replayed || data.status !== 'active'
          ? 'Your earlier reminder request was already handled. Current status: '+data.status+' · '+when+'.'
          : 'Reminder scheduled for '+when+'.');
      }
    } catch (error) {
      if (!responseCurrent(session) || session.pending !== pending) return;
      if (error?.status && error.status < 500) {
        session.pending = null;
        if ([401,403,404,410,419].includes(error.status)) { session.selection = null; reader.replaceChildren(); reader.hidden = true; }
        else if (error.status === 409) { session.selection = null; reader.replaceChildren(); reader.hidden = true; }
        display(pending.kind === 'reminder' && (error.status === 400 || error.status === 422)
          ? 'That reminder time could not be scheduled. Check the date, time and time zone, then try again.' : errorMessage(error));
      } else {
        display('The result of your request is not confirmed. Retry checks the same request safely.', () => { void sendPending(session); });
      }
    } finally {
      if (current(session) && (session.pending === pending || !session.pending)) {
        busy(session, false);
        if (session.pending) {
          for (const control of reader.querySelectorAll('button')) control.disabled = true;
          for (const control of reader.querySelectorAll('input')) control.disabled = true;
        }
      }
    }
  }
  async function openOrigin(session) {
    const value = session.selection;
    if (!current(session) || session.busy || session.pending || !positive(value?.origin.message_id)) return;
    busy(session, true); display('Checking the original Chat…');
    try {
      const data = await request(session, {action:'read', reference:value.reference});
      if (!responseCurrent(session)) return;
      const fresh = entry(data.research, session);
      if (!fresh || fresh.result_hash !== value.result_hash || fresh.origin.conversation_id !== value.origin.conversation_id
        || fresh.origin.message_id !== value.origin.message_id) throw Object.assign(new Error('Research changed.'), {status:403});
      const live = continuity();
      if (live?.isBusy?.()) { display('Finish the current Chat turn before opening the original result.'); return; }
      const origin = copy(fresh.origin);
      leave();
      try {
        if (await live?.openConversation?.(origin.conversation_id, {messageId:origin.message_id}) === false) {
          live?.showTurnNotice?.('The original Chat could not be opened. Try opening the result again.');
        }
      } catch (_) { live?.showTurnNotice?.('The original Chat could not be opened. Your current Chat is kept.'); }
    } catch (error) {
      if (current(session)) { reader.replaceChildren(); session.selection = null; display(errorMessage(error)); }
    } finally { if (current(session)) busy(session, false); }
  }
  function reload() {
    const session = active;
    if (!current(session) || session.busy || session.pending) return;
    if (session.selection) void readResult(session, session.selection.reference);
    else void loadList(session);
  }
  async function openLibrary() {
    const session = await begin();
    if (!session) return false;
    await loadList(session); return current(session);
  }
  async function openResult(selected, options = {}) {
    const ref = reference(selected);
    if (!ref || options.resultHash !== undefined && !hex(options.resultHash,64)) return false;
    const session = await begin();
    if (!session) return false;
    await readResult(session, ref, options.resultHash || null); return current(session);
  }
  function attachMessage(element, marker) {
    if (!element?.isConnected || attached.has(element) || !reference(marker?.reference)
      || marker.owner_user_id !== owner || marker.agent_id !== agent || !positive(marker.conversation_id)
      || marker.conversation_id !== Number(element.dataset.chatConversationId)
      || marker.result_hash !== undefined && !hex(marker.result_hash,64)) return false;
    const ref = reference(marker.reference), cid = marker.conversation_id, hash = marker.result_hash;
    const actions = node('div', '', 'vp3-media-research-actions'); actions.dataset.mediaResearchActions = '';
    const open = button('Open result', () => {
      if (!allowed() || !element.isConnected || continuity()?.conversationId?.() !== cid) return;
      void openResult(ref, hash ? {resultHash:hash} : {});
    }, 'researchOpenResult');
    actions.append(open);
    (element.querySelector('[data-research-canvas]') || element.querySelector('[data-research-canvas-run-id]') || element.querySelector('.message-body') || element).append(actions);
    attached.add(element); return true;
  }
  window.VP3MediaResearchV1 = Object.freeze({version:1, openLibrary, openResult, attachMessage, close:leave});
  for (const host of [document.querySelector('.chat-topbar-actions'), document.querySelector('.chat-player-page-head')]) {
    if (host) {
      const open = host.querySelector('[data-media-research-open]') || node('button');
      open.type = 'button'; open.dataset.mediaResearchOpen = '';
      open.className = 'vp3-media-research-launch';
      open.setAttribute('aria-label', 'Research library');
      open.title = 'Research library — reopen saved artist and topic reports';
      open.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M3 4.5h5a4 4 0 0 1 4 4v12a4 4 0 0 0-4-4H3zM21 4.5h-5a4 4 0 0 0-4 4v12a4 4 0 0 1 4-4h5z"/></svg>';
      // The shared profile menu remains the final header control.
      const profile = host.querySelector('.member-profile-menu');
      if (profile) host.insertBefore(open, profile); else host.append(open);
    }
  }
  for (const open of document.querySelectorAll('[data-media-research-open]')) {
    open.addEventListener('click', () => { void openLibrary(); });
  }
  for (const element of thread.querySelectorAll('.message')) if (element._vp3MediaResearchV1) attachMessage(element, element._vp3MediaResearchV1);
  let destination = null;
  function preservedDestination() {
    const hint = continuity()?.mediaResearchDestination?.();
    return hint && hint.agentId === agent && positive(hint.runId) && positive(hint.conversationId)
      ? {run:hint.runId, cid:hint.conversationId} : null;
  }
  destination = preservedDestination();
  try {
    const url = new URL(location.href), raw = url.searchParams.get('media_research_run');
    const routeAgent = url.searchParams.get('agent'), routeChat = url.searchParams.get('conversation_id');
    if (!destination && ['media_research_run','conversation_id','agent'].every(key => url.searchParams.getAll(key).length === 1)
      && raw && /^[1-9][0-9]*$/.test(raw) && positive(Number(raw))
      && routeChat && /^[1-9][0-9]*$/.test(routeChat) && positive(Number(routeChat))
      && (routeAgent === String(agent) || agent === 0 && routeAgent === 'system')) {
      destination = {run:Number(raw), cid:Number(routeChat)};
    }
  } catch (_) {}
  function openDestination() {
    if (!destination) destination = preservedDestination();
    if (!destination || !allowed() || continuity()?.isBusy?.() || continuity()?.conversationId?.() !== destination.cid) return;
    const target = destination; destination = null;
    continuity()?.consumeMediaResearchDestination?.();
    try {
      const url = new URL(location.href); url.searchParams.delete('media_research_run');
      window.history?.replaceState?.(window.history.state, '', url.href);
    } catch (_) {}
    void openResult({kind:'initiative',run_id:target.run});
  }
  for (const event of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','vp3:participant-task-context']) {
    window.addEventListener(event, received => {
      if (event !== 'stonefellow:chat-context-changing' || received.detail?.initialRestore !== true) destination = null;
      const wasOpen = thread.dataset.view === 'research'; clear(); if (wasOpen) continuity()?.showChatView?.();
    });
  }
  window.addEventListener('vp3:chat-canvas-view-changed', () => {
    panel.hidden = thread.dataset.view !== 'research';
    if (panel.hidden && active) clear();
  });
  window.addEventListener('pagehide', () => { suspended = true; clear(); });
  window.addEventListener('pageshow', () => { suspended = false; });
  window.addEventListener('focus', () => { if (active && !active.pending) reload(); });
  window.addEventListener('online', () => { if (active && !active.pending) reload(); });
  window.addEventListener('vp3:chat-context-ready', () => { if (active && !current(active)) clear(); openDestination(); });
  openDestination();
})();
