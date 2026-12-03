(() => {
  'use strict';
  const node = (tag, text, className = '') => {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = String(text);
    if (className) element.className = className;
    return element;
  };
  const date = value => Number.isFinite(value) && value > 0 ? new Date(value * 1000).toLocaleString() : 'Not yet checked';
  const local = value => { try { const url = new URL(value, location.href); return url.origin === location.origin && !url.username && !url.password ? url : null; } catch { return null; } };
  async function read(config, endpoint, fields, signal) {
    const url = local(endpoint);
    if (!url || !/^[1-9]\d*$/.test(config.owner_key || '')) throw Error('Reload this account to continue.');
    const response = await fetch(url, {method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error', signal,
      headers:{'Content-Type':'application/json'}, body:JSON.stringify({owner_key:config.owner_key,csrf_token:config.csrf,...fields})});
    const value = await response.json();
    if (!response.ok || value.ok !== true || value.owner_key !== config.owner_key) throw Error(value.error || 'This account view could not be verified. Reload and retry.');
    return value;
  }
  window.addEventListener('pageshow',event => { if (event.persisted) location.reload(); });

  const admin = document.querySelector('[data-github-connection-status]');
  if (admin) {
    const cfg = window.VP3_GITHUB_CONNECTION_STATUS_V1;
    if (!cfg) return;
    const $ = selector => admin.querySelector(selector), status = $('[data-github-admin-status]'), rows = $('[data-github-admin-users]');
    let pages = [0], next = null, sequence = 0, request = null, timer = 0, disposed = false;
    const clear = () => { rows.replaceChildren(); next = null; $('[data-github-admin-next]').disabled = true; };
    async function update() {
      if (disposed || document.hidden) return;
      const generation = ++sequence; request?.abort(); clearTimeout(timer); const control = request = new AbortController();
      const timeout = setTimeout(() => control.abort(), 20000); $('[data-github-admin-prev]').disabled = true; $('[data-github-admin-next]').disabled = true; status.textContent = 'Reading saved connection status…';
      try {
        const result = await read(cfg,cfg.endpoint,{action:'status',before:pages.at(-1)},control.signal);
        if (disposed || generation !== sequence) return;
        const data = result.connections;
        if (!Array.isArray(data?.users) || data.users.some(row => Object.keys(row).some(key => !['user_id','display_name','status'].includes(key)))) throw Error('Connection status could not be verified.');
        clear();
        for (const user of data.users) {
          const row = node('article',undefined,'github-admin-status-row');
          row.append(node('strong',user.display_name),node('span','VP3 user #'+user.user_id,'pr-muted'),
            node('span',({connected:'Connected',disconnected:'Disconnected',reauthorize:'Needs reconnect'})[user.status] || 'Needs reconnect','github-dashboard-badge'));
          rows.append(row);
        }
        next = Number.isSafeInteger(data.next_before) && data.next_before > 0 ? data.next_before : null;
        status.textContent = data.available ? 'Saved connection status refreshed at '+new Date().toLocaleTimeString()+'. GitHub content remains private.' : 'Run Database Upgrade to read connection status.';
        if (!data.users.length) rows.append(node('p','No users on this page.'));
      } catch (error) { if (generation === sequence && !disposed) { clear(); status.textContent = error.name === 'AbortError' ? 'Status could not be confirmed. Retry to verify it.' : error.message; } }
      finally {
        clearTimeout(timeout);
        if (generation === sequence && !disposed) {
          $('[data-github-admin-prev]').disabled = pages.length <= 1; $('[data-github-admin-next]').disabled = !next;
          $('[data-github-admin-page]').textContent = 'User page '+pages.length;
          if (!document.hidden) timer = setTimeout(() => void update(),60000);
        }
      }
    }
    $('[data-github-admin-refresh]').addEventListener('click',() => void update());
    $('[data-github-admin-next]').addEventListener('click',() => { if (next) { pages.push(next); clear(); void update(); } });
    $('[data-github-admin-prev]').addEventListener('click',() => { if (pages.length > 1) { pages.pop(); clear(); void update(); } });
    document.addEventListener('visibilitychange',() => { sequence++; request?.abort(); clearTimeout(timer); clear(); if (!document.hidden) void update(); });
    window.addEventListener('pagehide',() => { disposed = true; sequence++; request?.abort(); clearTimeout(timer); clear(); });
    void update(); return;
  }

  const root = document.querySelector('[data-github-workspace]'), cfg = window.VP3_GITHUB_WORKSPACE_V1;
  const panel = root?.querySelector('[data-github-dashboard]');
  if (!root || !cfg || !panel) return;
  const $ = selector => panel.querySelector(selector), status = $('[data-github-dashboard-status]');
  const cards = $('[data-github-dashboard-cards]'), groups = $('[data-github-dashboard-groups]');
  const repository = $('[data-github-dashboard-repository]'), group = $('[data-github-dashboard-group]'), filter = $('[data-github-dashboard-filter]');
  const tabs = [...root.querySelectorAll('[data-github-tab]')];
  let data = null, pages = [''], next = null, generation = 0, request = null, timer = 0, disposed = false;
  const active = () => root.dataset.githubActiveTab === 'overview';
  const dependencyLabels = {observed_clear:'Observed checks clear',waiting_dependencies:'Waiting for dependencies',merged:'Merge observed',
    merged_dependencies_unverified:'Merged · prerequisites unverified',conflict:'Merge conflict',failure:'Checks need attention',changes_requested:'Changes requested',
    draft:'Draft PR',pending:'Checks pending',review_changed:'Review changed source',unverified:'Unverified',closed:'Closed without merge'};
  const clear = () => {
    root.dispatchEvent(new CustomEvent('vp3:github-dashboard-cleared'));
    data = null; next = null; cards.replaceChildren(); groups.replaceChildren(); $('[data-github-dashboard-summary]').replaceChildren();
    repository.replaceChildren(new Option('All repositories','')); group.replaceChildren(new Option('All saved watches',''));
    $('[data-github-dashboard-health]').textContent = ''; $('[data-github-dashboard-result-count]').textContent = '';
    $('[data-github-dashboard-next]').disabled = true;
  };
  function chatLink(project) {
    const address = local(project.chat_url), expected = local(cfg.chat_path);
    if (!address || !expected || address.pathname !== expected.pathname || address.hash ||
        [...address.searchParams.keys()].some(key => !['agent','conversation_id'].includes(key)) ||
        !/^\d+$/.test(address.searchParams.get('agent') || '') || !/^[1-9]\d*$/.test(address.searchParams.get('conversation_id') || '')) return null;
    const link = node('a','Open original Chat'); link.href = address.href; return link;
  }
  function prLink(watch) {
    if (!watch.access_current || !/^[A-Za-z0-9-]+\/[A-Za-z0-9_.-]+$/.test(watch.repository || '') || !Number.isSafeInteger(watch.number) || watch.number < 1) return null;
    const link = node('a','#'+watch.number+' · '+watch.title);link.href = 'https://github.com/'+watch.repository+'/pull/'+watch.number;
    link.target = '_blank';link.rel = 'noopener noreferrer';return link;
  }
  const matching = (watch, selected) => selected === 'all' || (selected === 'needs_attention'
    ? ['attention','failing','review','unverified'].includes(watch.category) : watch.category === selected);
  function renderRows() {
    if (!data) return;
    const selectedGroup = data.groups.items.find(item => item.id === group.value);
    const context = data.watches.filter(watch => (!repository.value || String(watch.repository_id) === repository.value)
      && (!selectedGroup || selectedGroup.watch_ids.includes(watch.id)));
    const summary = $('[data-github-dashboard-summary]'); summary.replaceChildren();
    for (const [key,label] of [['all','Saved watches'],['needs_attention','Needs attention'],['waiting','Waiting for checks'],['checks_passed','Checks passed'],['merged','Merge observed']]) {
      const button = node('button',undefined,'github-dashboard-metric');button.type = 'button';button.setAttribute('aria-pressed',String(filter.value === key));
      button.append(node('strong',context.filter(watch => matching(watch,key)).length),node('span',label));
      button.addEventListener('click',() => { filter.value = key; renderRows(); });summary.append(button);
    }
    const found = context.filter(watch => matching(watch,filter.value));cards.replaceChildren();
    $('[data-github-dashboard-result-count]').textContent = 'Showing '+found.length+' of '+context.length+' saved watches in this selection.';
    for (const watch of found) {
      const article = node('article',undefined,'github-dashboard-card');article.dataset.watchId = watch.id;
      const heading = node('h3');heading.append(prLink(watch) || node('span',watch.title));article.append(heading);
      if (watch.repository) article.append(node('p',watch.repository,'pr-muted'));
      const badge = node('span',watch.label,'github-dashboard-badge');badge.dataset.category = watch.category;article.append(badge);
      if (watch.observed_state && watch.category === 'unverified') article.append(node('p','Last observed check state: '+watch.observed_state+'. Current status is unverified.'));
      if (watch.head) {
        const details = node('dl',undefined,'github-dashboard-source');
        for (const [label,value] of [['PR head',watch.head],['Base commit',watch.base_sha],['Branches',watch.branch+' → '+watch.base]]) details.append(node('dt',label),node('dd',value));
        article.append(details);
      }
      if (watch.counts && Object.keys(watch.counts).length) article.append(node('p',Object.entries(watch.counts).filter(([,count]) => count > 0).map(([name,count]) => count+' '+name).join(' · '),'pr-muted'));
      article.append(node('p','Last successful server check: '+date(watch.last_checked_epoch),'pr-muted'),node('p',watch.health?.message || 'Current observation unavailable.','pr-muted'));
      const links = node('div',undefined,'github-dashboard-links');
      for (const project of data.groups.items.filter(item => item.watch_ids.includes(watch.id))) { const link = chatLink(project);if (link) links.append(link); }
      if (links.childElementCount) article.append(links);
      if(watch.access_current && watch.head && watch.watch_revision){const control=node('div',undefined,'github-ci-insights');control.dataset.githubCiWatch=watch.id;control.dataset.watchRevision=watch.watch_revision;control.dataset.head=watch.head;control.dataset.baseSha=watch.base_sha;control.dataset.repository=watch.repository;control.dataset.number=String(watch.number);const button=node('button','CI performance','button');button.type='button';button.dataset.githubCiOpen='';button.setAttribute('aria-expanded','false');control.append(button);article.append(control);}
      cards.append(article);
    }
    root.dispatchEvent(new CustomEvent('vp3:github-dashboard-rendered'));
    if (!found.length) cards.append(node('p',data.watches.length ? 'No saved watches match these filters.' : 'No saved watches yet. Use Watches & pull requests to choose Watch PR.'));
  }
  function renderGroups() {
    groups.replaceChildren();
    for (const project of data.groups.items) {
      const article = node('article',undefined,'github-dashboard-card');article.dataset.groupId = project.id;
      article.append(node('h3','Watch group · '+project.count+' PR'+(project.count === 1 ? '' : 's')),node('p','Saved '+date(project.created_epoch),'pr-muted'));
      const graph = project.dependencies;
      if (!graph.available) article.append(node('p',graph.reason === 'upgrade_required' ? 'Run Database Upgrade to show dependency plans.' : 'Dependency evidence is unavailable. Review current access in the original Chat.'));
      else if (!graph.saved) article.append(node('p','No reviewed dependency plan saved. Review relationships in the original Chat.'));
      else {
        const ordered = node('ol',undefined,'github-dashboard-order'), nodes = new Map(graph.nodes.map(item => [item.watch_id,item]));
        for (const id of graph.order) {
          const item = nodes.get(id), watch = data.watches.find(row => row.id === id);if (!item) continue;
          const row = node('li');row.append(node('strong',(watch?.number ? '#'+watch.number+' · ' : '')+(watch?.title || 'Saved watch')),
            node('span',dependencyLabels[item.status] || 'Unverified'));
          if (item.blocking_dependencies?.length) row.append(node('small','Waiting for '+item.blocking_dependencies.map(required => {
            const source = data.watches.find(watch => watch.id === required);return source?.number ? 'PR #'+source.number : 'a saved prerequisite';
          }).join(', ')));
          ordered.append(row);
        }
        article.append(ordered);
      }
      const link = chatLink(project);if (link) article.append(link);
      article.dataset.githubReleaseGroup=project.id;article.dataset.agentId=String(project.agent_id);article.dataset.conversationId=String(project.conversation_id);const release=node('button','Release packages','button');release.type='button';release.dataset.githubReleaseOpen='';release.setAttribute('aria-expanded','false');article.append(release);groups.append(article);
    }
    if (!data.groups.items.length) groups.append(node('p',data.groups.available ? 'No available original Chat groups on this page.' : 'Private Chat watch groups appear after you enable permitted GitHub Agent reading and save a group in Chat.'));
  }
  async function update(reset = false) {
    if (!active() || document.hidden || disposed) return;
    if (reset) pages = [''];
    const current = ++generation;request?.abort();clearTimeout(timer);const control = request = new AbortController();
    const timeout = setTimeout(() => control.abort(),20000); $('[data-github-dashboard-prev]').disabled = true; $('[data-github-dashboard-next]').disabled = true;status.textContent = 'Reading your saved observations…';
    try {
      const result = await read(cfg,cfg.dashboard_endpoint,{action:'overview',cursor:pages.at(-1)},control.signal);
      if (current !== generation || !active() || disposed) return;
      const value = result.dashboard;
      if (!Array.isArray(value?.watches) || !Array.isArray(value.groups?.items) || value.merge_authorized !== false) throw Error('Saved observations could not be verified.');
      const oldRepo = repository.value, oldGroup = group.value;data = value;next = typeof data.groups.next_cursor === 'string' ? data.groups.next_cursor : null;
      repository.replaceChildren(new Option('All repositories',''));
      const repositories = new Map(data.watches.filter(watch => watch.repository).map(watch => [String(watch.repository_id),watch.repository]));
      for (const [id,name] of repositories) repository.append(new Option(name,id));if (repositories.has(oldRepo)) repository.value = oldRepo;
      group.replaceChildren(new Option('All saved watches',''));
      for (const project of data.groups.items) group.append(new Option('Watch group · '+project.count+' PRs · '+date(project.created_epoch),project.id));
      if (data.groups.items.some(item => item.id === oldGroup)) group.value = oldGroup;
      $('[data-github-dashboard-health]').textContent = data.health?.message || 'Worker health could not be verified.';
      status.textContent = !data.available ? 'Run Database Upgrade to enable the saved-watch overview.' : !data.connected
        ? 'Reconnect GitHub to view your permitted observations.' : 'Saved observations refreshed '+date(data.as_of_epoch)+'. The server worker performs GitHub checks.';
      renderRows();renderGroups();
    } catch (error) {
      if (current === generation && !disposed) { clear();status.textContent = error.name === 'AbortError' ? 'The overview could not be confirmed. Retry to verify current access and observations.' : error.message; }
    } finally {
      clearTimeout(timeout);
      if (current === generation && !disposed) {
        $('[data-github-dashboard-prev]').disabled = pages.length <= 1; $('[data-github-dashboard-next]').disabled = !next;
        $('[data-github-dashboard-page]').textContent = 'Group page '+pages.length;
        if (active() && !document.hidden) timer = setTimeout(() => void update(),60000);
      }
    }
  }
  function select(view, focus = false) {
    generation++;request?.abort();clearTimeout(timer);clear();root.dataset.githubActiveTab = view;
    for (const tab of tabs) { const chosen = tab.dataset.githubTab === view;tab.setAttribute('aria-selected',String(chosen));tab.tabIndex = chosen ? 0 : -1;if (chosen && focus) tab.focus(); }
    panel.hidden = view !== 'overview';root.querySelector('#github-watches-panel').hidden = view !== 'watches';
    root.dispatchEvent(new CustomEvent('vp3:github-view'));
    if (view === 'overview') void update(true);
  }
  for (const tab of tabs) {
    tab.addEventListener('click',() => {history.replaceState(null,'','#'+tab.dataset.githubTab);select(tab.dataset.githubTab);});
    tab.addEventListener('keydown',event => {
      if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
      event.preventDefault();const position = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length-1 : (tabs.indexOf(tab)+(event.key === 'ArrowRight' ? 1 : -1)+tabs.length)%tabs.length;
      history.replaceState(null,'','#'+tabs[position].dataset.githubTab);select(tabs[position].dataset.githubTab,true);
    });
  }
  root.querySelector('[data-github-show-watches]').addEventListener('click',event => {event.preventDefault();history.replaceState(null,'','#watches');select('watches',true);});
  for (const field of [repository,group,filter]) field.addEventListener('change',renderRows);
  $('[data-github-dashboard-refresh]').addEventListener('click',() => void update());
  $('[data-github-dashboard-next]').addEventListener('click',() => {if (next) {pages.push(next);clear();void update();}});
  $('[data-github-dashboard-prev]').addEventListener('click',() => {if (pages.length > 1) {pages.pop();clear();void update();}});
  window.addEventListener('vp3:github-access-changed',() => {
    generation++;request?.abort();clearTimeout(timer);clear();
    status.textContent = 'GitHub access changed. Refresh to verify your permitted observations.';
  });
  document.addEventListener('visibilitychange',() => {generation++;request?.abort();clearTimeout(timer);clear();if (!document.hidden && active()) void update();});
  window.addEventListener('pagehide',() => {disposed = true;generation++;request?.abort();clearTimeout(timer);clear();});
  window.addEventListener('hashchange',() => select(location.hash === '#watches' ? 'watches' : 'overview'));
  select(location.hash === '#watches' ? 'watches' : 'overview');
})();
