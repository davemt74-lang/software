(() => {
  'use strict';
  if (window.VP3ProductionEmailV1) return;
  const cfg = window.VP3_PRODUCTION_EMAIL_V1;
  if (!cfg || !/^[1-9]\d*$/.test(cfg.ownerKey) || !cfg.csrf || !cfg.binding) return;
  const endpoint = new URL(cfg.endpoint, location.href), desk = new URL(cfg.deskUrl, location.href);
  if (endpoint.origin !== location.origin || desk.origin !== location.origin) return;
  const entries = new Set(), readers = new WeakSet();
  const el = (tag, text, cls) => { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (cls) n.className = cls; return n; };
  const id = () => crypto.randomUUID().replaceAll('-', '');
  const button = (label, fn) => { const b = el('button', label); b.type = 'button'; b.addEventListener('click', fn); return b; };
  function field(host, label, type = 'select') {
    const l = el('label', undefined, 'production-email-field'), input = el(type === 'select' ? 'select' : 'input');
    const title=el('span',label);title.id='production-email-label-'+id();input.setAttribute('aria-labelledby',title.id);
    if (type !== 'select') input.type = type; l.append(title, input); host.append(l); return input;
  }
  function options(select, rows, placeholder) {
    if (placeholder !== undefined) select.replaceChildren(new Option(placeholder, ''));
    for (const row of rows) select.append(new Option(row.title || 'Untitled', row.id));
  }
  function scope() {
    const chat = window.STONEFELLOW_CHAT, live = window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
    return {user: chat?.userId, binding: chat?.workingAttentionBinding,
      agent: typeof live?.agentId === 'function' ? live.agentId() : chat?.agentId,
      conversation: typeof live?.conversationId === 'function' ? live.conversationId() : undefined};
  }
  function entry(root, isCurrent = () => true) {
    const initial = scope(), e = {root, disposed: false, requests: new Set()};
    e.current = () => {
      if (e.disposed || !root.isConnected || !isCurrent() || window.VP3_PRODUCTION_EMAIL_V1 !== cfg
          || window.VP3ParticipantContinuity?.selectedContext?.()) return false;
      const now = scope();
      return (now.user === undefined || String(now.user) === cfg.ownerKey)
        && (now.binding === undefined || now.binding === cfg.binding)
        && now.agent === initial.agent && now.conversation === initial.conversation;
    };
    e.destroy = () => { e.disposed = true; for (const c of e.requests) c.abort(); e.requests.clear(); root.replaceChildren(); entries.delete(e); };
    entries.add(e); return e;
  }
  async function request(e, action, data = {}) {
    if (!e.current() || e.blocked || document.hidden) throw Error('Reopen this email action in your current account.');
    const c = new AbortController(); e.requests.add(c); const timer = setTimeout(() => c.abort(), 35000);
    try {
      const response = await fetch(endpoint, {method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: c.signal,
        headers: {'Content-Type': 'application/json', 'X-VP3-Working-Attention': cfg.binding},
        body: JSON.stringify({action, csrf_token: cfg.csrf, ...data})});
      const d = await response.json();
      if (!e.current()) throw Error('The account or email view changed. Reopen this action.');
      if (!response.ok || !d?.ok) {
        if ([401, 403, 419].includes(response.status)) {
          e.blocked=true;for (const p of e.root.querySelectorAll('[data-email-private]')) p.replaceChildren();
          for(const c of e.root.querySelectorAll('button,input,select'))c.disabled=true;
          const note=el('p','Email access changed. Reopen this email action in your account.','production-email-error');note.setAttribute('role','alert');e.root.append(note);
        }
        throw Error(d?.error || 'The email action could not be confirmed.');
      }
      return d;
    } catch (error) {
      if (error.name === 'AbortError') throw Error('The response timed out. Retry Add to confirm its saved result, or retry the search.');
      if(error instanceof TypeError || error instanceof SyntaxError)throw Error('The response could not be confirmed. Retry Add to confirm its saved result, or retry the search.');
      throw error;
    } finally { clearTimeout(timer); e.requests.delete(c); }
  }
  function sharing(host) {
    const l = el('label', undefined, 'production-email-sharing'), c = el('input'); c.type = 'checkbox';
    l.append(c, document.createTextNode('Share this email with the production team')); host.append(l,
      el('p', 'Shared emails are read-only. Leave this unchecked to keep the email private. Sharing an email does not share other story content.', 'production-email-help')); return c;
  }
  function resultText(d) {const visibility=d.shared?'Shared with the team.':'Private to you.';return d.already_added?'This email is already on the production · '+visibility+' Its existing sharing and story were kept.':'Email added to production · '+visibility;}
  function destinationStories(e, host, getProduction) {
    const select = field(host, 'Story (optional)'); options(select, [], 'Production desk');
    let generation = 0, next = ''; const more = button('More stories', () => load(true)); more.hidden = true; host.append(more);
    async function load(append = false) {
      const pid = getProduction(), version = ++generation; more.hidden = true; if (!append) options(select, [], 'Production desk');
      select.disabled = true; if (!pid) return;
      try { const d = await request(e, 'email_destinations', {production_id: pid, ...(append && next ? {after: next} : {})});
        if (!e.current() || version !== generation || pid !== getProduction()) return;
        options(select, d.stories); next = d.next || ''; more.hidden = !next; select.disabled = false;
      } catch (error) { if (e.current() && version === generation) { select.disabled = true; host.append(el('p', error.message, 'production-email-error')); } }
    }
    return {select, load};
  }
  function attachForm(e, host, getSelection, getProduction, stories, onAdded) {
    const share = sharing(host), status = el('p', '', 'production-email-status'); status.setAttribute('role', 'status');
    let intent = null, busy = false;
    const add = button('Add email to production', async () => {
      if (busy || !e.current() || stories.select.disabled) return;
      const source = getSelection(), production = getProduction(); if (!source || !production) { status.textContent = 'Choose a production and preview an incoming email first.'; return; }
      const payload = {production_id: production, ...source, story_id: stories.select.value || null, shared: share.checked};
      const key = JSON.stringify(payload); if (!intent || intent.key !== key) intent = {key, operation_id: id()};
      busy = true; add.disabled = true; status.textContent = 'Adding the selected email…';
      try { const d = await request(e, 'email_attach', {...payload, operation_id: intent.operation_id});
        if (!e.current()) return; status.textContent = resultText(d); intent = null;
        await onAdded?.(d, resultText(d));
      } catch (error) { if (e.current()) status.textContent = error.message; }
      finally { busy = false; if (e.current()) update(); }
    });
    function update() { add.disabled = busy || e.blocked || !getSelection() || !getProduction() || stories.select.disabled; }
    stories.select.addEventListener('change', update); host.append(add, status);
    return {share, update, status};
  }
  function picker(host, {productionId, initialRef = '', onAdded, isCurrent} = {}) {
    host.classList.add('production-email'); const e = entry(host, isCurrent); let ready = '', generation = 0, next = '';
    host.append(el('p', 'Select incoming email from your connected inbox. Search reads message headers; Preview opens only the email you choose.', 'production-email-help'));
    const search = el('form', undefined, 'production-email-search'), account = field(search, 'Your connected inbox');
    const query = field(search, 'Search incoming email', 'search'); query.maxLength = 500; query.placeholder = 'Sender, subject or Gmail search';
    const find = el('button', 'Search emails'); find.type = 'submit'; find.disabled=true;account.disabled=true;search.append(find); host.append(search);
    const status = el('p', '', 'production-email-status'); status.setAttribute('role', 'status'); host.append(status);
    const rows = el('div', undefined, 'production-email-results'); rows.dataset.emailPrivate = 'true'; host.append(rows);
    const more = button('More emails', () => list(true)); more.hidden = true; host.append(more);
    const preview = el('section', undefined, 'production-email-preview'); preview.dataset.emailPrivate = 'true';preview.tabIndex=-1;preview.setAttribute('aria-label','Selected incoming email');preview.hidden = true; host.append(preview);
    const routes = el('div'); host.append(routes); const stories = destinationStories(e, routes, () => productionId);
    const form = attachForm(e, host, () => ready ? {selection_ref: ready} : null, () => productionId, stories, onAdded);
    function reset() { ++generation; ready = ''; next = ''; rows.replaceChildren(); preview.replaceChildren(); preview.hidden = true; more.hidden = true; form.update(); }
    query.addEventListener('input', reset); account.addEventListener('change', reset);
    async function show(ref) {
      const version = ++generation; ready = ''; form.share.checked = false; form.update(); preview.hidden = false; preview.replaceChildren(el('p', 'Opening the selected email…'));
      try { const d = await request(e, 'email_preview', {production_id: productionId, ref}); if (!e.current() || generation !== version) return;
        preview.replaceChildren(el('h3', d.message.subject || '(No subject)'), el('p', 'From: ' + d.message.from), el('p', d.message.to ? 'To: ' + d.message.to : ''),
          el('p', d.message.body || 'This email has no readable text.', 'production-email-body'));
        ready = d.ref; form.update();preview.focus({preventScroll:true});preview.scrollIntoView({block:'nearest'});
      } catch (error) { if (e.current() && generation === version) preview.replaceChildren(el('p', error.message, 'production-email-error')); }
      finally { if(e.current())find.disabled=!!e.blocked; }
    }
    async function list(append = false) {
      if (!account.value) { status.textContent = 'Connect Gmail with read permission to choose incoming email.'; return; }
      const cursor = append ? next : ''; if (!append) reset(); const version = ++generation;
      find.disabled = true; more.hidden = true; status.textContent = 'Searching your incoming email…';
      try { const d = await request(e, 'email_picker', {production_id: productionId, connection_id: Number(account.value), query: query.value.trim(), ...(cursor ? {cursor} : {})});
        if (!e.current() || generation !== version) return;
        for (const m of d.items) { const row = el('article', undefined, 'production-email-result'); row.append(el('h3', m.subject || '(No subject)'),
          el('p', m.from), el('small', m.received_at_ms ? new Date(m.received_at_ms).toLocaleString() : ''), el('p', m.snippet), button('Preview email', () => show(m.ref))); rows.append(row); }
        next = d.next || ''; more.hidden = !next; status.textContent = d.items.length ? 'Choose Preview email to review an individual message.' : next ? 'No incoming emails on this page. Use More emails.' : 'No matching incoming email.';
      } catch (error) { if (e.current() && generation === version) status.textContent = error.message; }
      finally { if (e.current()) find.disabled = !!e.blocked; }
    }
    search.addEventListener('submit', event => { event.preventDefault(); void list(); }); form.update();
    void (async () => { try { const d = await request(e, 'choices', {production_id: productionId, kind: 'email'}); if (!e.current()) return;
      options(account, d.items, d.items.length ? undefined : 'No connected inbox'); if (d.items.length) account.value = String(d.items[0].id);
      account.disabled=!d.items.length;find.disabled=!d.items.length;status.textContent=d.items.length?'Choose Search emails when you are ready.':'Connect Gmail with read permission to choose incoming email.';
      await stories.load(); form.update(); if (initialRef) await show(initialRef);
    } catch (error) { if (e.current()) status.textContent = error.message; } })();
    return e;
  }
  function mountReader(parent, message, panelHost = null) {
    const token = message?.capture_source;
    if (!parent || readers.has(parent) || typeof token !== 'string' || !/^[a-f0-9]{2,6000}$/.test(token)) return false;
    readers.add(parent); const root = el('section', undefined, 'production-email production-email-reader'); parent.append(root);
    const e = entry(root), panel = el('div'); panel.hidden = true; panel.dataset.emailPrivate = 'true';
    let loaded = false, after = '', busy = false;
    const open = button('Add to production', async () => {
      if (!e.current() || busy) return; panel.hidden = !panel.hidden; if (panel.hidden || loaded) return;
      busy = true; open.disabled = true;
      try { await productions(); loaded = true; } catch (error) { if (e.current()) status.textContent = error.message; }
      finally { busy = false; if (e.current()) open.disabled = !!e.blocked; }
    }); root.append(open);
    (panelHost || root).append(panel);
    if (panelHost) {
      panel.className = 'production-email';
      const destroy = e.destroy;
      e.destroy = () => { panel.remove(); destroy(); };
    }
    panel.append(el('p', 'Choose a production you own. Only this selected incoming email will be linked.', 'production-email-help'));
    const production = field(panel, 'Production'); options(production, [], 'Choose a production');
    const more = button('More productions', () => productions(true)); more.hidden = true; panel.append(more);
    const stories = destinationStories(e, panel, () => production.value);
    const form = attachForm(e, panel, () => ({reader_source: token}), () => production.value, stories, (d, text) => {
      const href = new URL(desk); href.searchParams.set('production', production.value);
      const link = el('a', 'Open production desk'); link.href = href.href; form.status.replaceChildren(document.createTextNode(text + ' '), link);
    }); const status = form.status;
    production.addEventListener('change', async () => { form.share.checked = false; const loading=stories.load();form.update();await loading;form.update(); });
    async function productions(append = false) { const d = await request(e, 'email_destinations', append && after ? {after} : {}); if (!e.current()) return;
      options(production, d.productions, append ? undefined : 'Choose a production'); after = d.next || ''; more.hidden = !after;
      status.textContent = d.productions.length ? '' : 'Create a production in Production Home before assigning email.'; }
    form.update(); return true;
  }
  new MutationObserver(() => { for (const e of entries) if (!e.root.isConnected || !e.current()) e.destroy(); }).observe(document.documentElement, {childList: true, subtree: true});
  window.addEventListener('stonefellow:chat-context-changing', () => { for (const e of [...entries]) e.destroy(); });
  window.VP3ProductionEmailV1 = Object.freeze({picker, mountReader});
})();
