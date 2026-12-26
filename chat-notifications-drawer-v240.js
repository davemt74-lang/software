(() => {
  'use strict';

  const cfg = window.STONEFELLOW_NOTIFICATION_DRAWER || {};
  if (!cfg.endpoint || !cfg.csrf || (!cfg.orbOnly && window.VP3_ACTIVITY_CENTER_INITIALIZED)) return;
  const pageBinding = String(cfg.workingAttentionBinding || '');
  const pageUserId = Number(cfg.userId || window.STONEFELLOW_CHAT?.userId || 0);
  const pageNamespace = Number(cfg.agentId || 0) > 0 ? 'agent:' + Number(cfg.agentId) : 'system';

  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'
  }[char]));
  const relative = value => {
    if (!value) return '';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return String(value);
    const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.max(1, Math.floor(seconds / 60))}m ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)}h ago`;
    if (seconds < 604800) return `${Math.floor(seconds / 86400)}d ago`;
    return date.toLocaleDateString();
  };
  const stateLabel = value => ({
    working:'Working', paused:'Paused', idle:'Idle', logged_out:'Logged out'
  }[String(value || '')] || String(value || 'Activity').replaceAll('_', ' '));
  const brainSourceLabel = value => ({
    agent_tool_history:'Agent tool / skill',
    agent_edit_event:'Stem Editor',
    transcript_analysis:'Transcription',
    agent_memory_item:'Agent Brain memory',
    personal_knowledge_item:'My Knowledge',
    agent_connection_activation:'Connected apps',
    agent_connection_email_followup:'Gmail follow-up',
    agent_proactive_event:'Agent opportunity'
  }[String(value || '')] || 'Agent activity');
  const brainOutcomeLabel = value => ({
    successful:'Worked',
    resolved:'Resolved',
    unsuccessful:"Didn't work",
    ignored:'Ignored',
    acted:'In progress'
  }[String(value || '')] || '');

  let missionUnread = 0;
  let state = null;
  let stateGeneration = 0;
  const checkedSources = new Map();
  const sourceLabels={notifications:'Notifications',brain:'Agent Brain',history:'History',eyes:'Agent Eyes'};
  let lastActivityRead = 0;
  // Put a deadline on the read only. Mutations use the existing ordered queue.
  async function readActivity(query){
    const controller=new AbortController();
    let timer;
    const deadline=new Promise((_,reject)=>{
      timer=setTimeout(()=>{controller.abort();reject(new Error('Activity timeout'));},30000);
    });
    const finish=window.VP3ChatConnectionDiagnosticsV1?.beginReport?.('activity-center',{
      owner:pageUserId,agent:Number(cfg.agentId||0),binding:pageBinding,
      cid:Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()||0)
    });
    try{
      const next=await Promise.race([request('state',null,query,controller.signal),deadline]);
      if(controller.signal.aborted)throw new Error('Activity timeout');
      const stream=next.activity_stream;
      finish?.(!stream?'unavailable':stream.complete===false||next.reader_issues?'partial':'loaded',
        200,stream?.items?.length,{sources:stream?.read_status,issues:next.reader_issues});
      return next;
    }catch(error){
      const expired=controller.signal.aborted;
      finish?.(expired?'timed out':[401,403,419].includes(error?.status)?'access denied':error?.status?'HTTP error':'network error',error?.status);
      if(expired)throw Object.assign(new Error('Activity timeout'),{timeout:true});
      throw error;
    }finally{clearTimeout(timer);}
  }
  let stateWrites = Promise.resolve();
  let pendingStateWrites = 0;
  async function requestState(action, payload = null, query = {}) {
    const generation = ++stateGeneration;
    const writing = action !== 'state';
    if (writing) pendingStateWrites++;
    try {
      const next = writing
        ? await (stateWrites = stateWrites.catch(() => {}).then(() => request(action, payload)))
        : await readActivity(query);
      if (generation !== stateGeneration) return false;
      state = next;
      lastActivityRead=Date.now();
      for(const [key,row] of Object.entries(next.activity_stream?.read_status||{})){
        if(!Object.hasOwn(sourceLabels,key))continue;
        if(['ready','limited'].includes(row.state))checkedSources.set(key,lastActivityRead);
        if(row.state==='forbidden')checkedSources.delete(key);
      }
      return true;
    } catch (error) {
      if (generation !== stateGeneration) return false;
      throw error;
    } finally {
      if (writing) pendingStateWrites--;
    }
  }
  let drawer = null;
  let backdrop = null;
  // Only the latest action can finish a transition, even when a close
  // timeout lands between reopening the drawer and its next paint.
  let drawerTransition = 0;
  let button = null;
  let activeTab = 'notifications';
  let busy = false;
  let attentionCursor = 0;
  let profileAttentionCursor = 0;
  let profileOrderCursor = 0;
  let connectionActivationCursor = 0;
  let attentionTimer = 0;
  let attentionRun = null;
  let attentionGeneration = 0;
  let attentionPageHidden = false;
  let speechQueue = Promise.resolve();
  let speechGeneration = 0;
  let activeSpeechCancel = null;
  let agentVoicePreference = cfg.agentVoiceEnabled !== false;
  let mainFeedOutcomeBusy = false;
  let mainFeedObserver = null;
  let mainFeedSyncQueued = false;
  let mainFeedRefreshTimer = 0;
  let profileAttention = null;
  let activityReadError = '';
  let activityScopeError = false;
  let historyRows = null;
  let historyReadError = false;
  let historyRefreshTimer = 0;
  let historyReading = false;
  let historyRefreshPending = false;
  let historyGeneration = 0;
  const activityDetails = new Set();

  function validateActivityScope(data = null) {
    const chat = window.STONEFELLOW_CHAT || {};
    if ((pageUserId && Number(chat.userId || pageUserId) !== pageUserId)
      || (Object.hasOwn(chat,'agentId') && Number(chat.agentId || 0) !== Number(cfg.agentId || 0))
      || (pageBinding && String(chat.workingAttentionBinding || cfg.workingAttentionBinding || '') !== pageBinding)
      || (data?.agent_namespace && data.agent_namespace !== pageNamespace)
      || (data?.activity_stream?.agent_namespace && data.activity_stream.agent_namespace !== pageNamespace)) {
      state = null;checkedSources.clear();lastActivityRead=0;
      clearHistoryRead();
      activityScopeError = true;
      activityReadError = 'Your Chat session changed. Reload Chat to see current activity.';
      render();
      throw Object.assign(new Error('Your Chat session changed. Reload Chat to see current activity.'),{status:403});
    }
  }

  async function request(action = 'state', payload = null, query = {}, signal = null) {
    validateActivityScope();
    const post = payload !== null;
    let url = cfg.endpoint;
    if (!post) {
      const target = new URL(cfg.endpoint, window.location.href);
      target.searchParams.set('action', action);
      target.searchParams.set('agent_id', String(Number(cfg.agentId || 0)));
      Object.entries(query || {}).forEach(([key,value]) => target.searchParams.set(key, String(value)));
      url = target.toString();
    }
    const headers = pageBinding ? {'X-VP3-Working-Attention':pageBinding} : {};
    const options = post ? {
      method:'POST',
      credentials:'same-origin',
      cache:'no-store',
      headers:{...headers,'Content-Type':'application/json'},
      body:JSON.stringify({action, csrf_token:cfg.csrf, agent_id:Number(cfg.agentId || 0), ...payload})
    } : {credentials:'same-origin', cache:'no-store',headers};
    if (!post && signal) options.signal = signal;
    const response = await fetch(url, options);
    const data = await response.json().catch(() => null);
    if(signal?.aborted)throw new Error('Read cancelled.');
    if (!response.ok || !data?.ok || data.complete === false) throw Object.assign(new Error(data?.error || 'Unable to load notifications.'), {status:response.status});
    validateActivityScope(data);
    if (action === 'state' && (!data.notifications || !Array.isArray(data.notifications.items) || !Number.isSafeInteger(data.notifications.unread) || data.notifications.unread < 0)) throw new Error('Notification counts could not be verified. Retry to load the current list.');
    return data;
  }

  function updateUnread() {
    const count = Number(state?.notifications?.unread || 0) + missionUnread;
    const tabCount=drawer?.querySelector('[data-notification-tab-count]');
    if(tabCount){tabCount.hidden=count<1;tabCount.textContent=count>99?'99+':String(count);}
    if (!button) return;
    let badge = button.querySelector(':scope > span');
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        button.appendChild(badge);
      }
      badge.textContent = count > 99 ? '99+' : String(count);
      badge.hidden = false;
    } else if (badge) {
      badge.hidden = true;
      badge.textContent = '0';
    }
    button.setAttribute('aria-label', count ? `Activity Center, ${count} unread notification${count === 1 ? '' : 's'}` : 'Activity Center');
  }

  function ownNotificationButton() {
    const menu = document.getElementById('chatNotificationMenu');
    const oldButton = document.getElementById('chatNotificationButton');
    const actions = document.querySelector('.chat-topbar-actions');
    const profile = document.getElementById('chatProfileMenu');
    if (!menu || !oldButton || !actions || !profile) return false;

    const oldDropdown = document.getElementById('chatNotificationDropdown');
    if (oldDropdown) oldDropdown.remove();

    const replacement = oldButton.cloneNode(true);
    replacement.setAttribute('aria-controls', 'chatNotificationDrawer');
    replacement.setAttribute('aria-haspopup', 'dialog');
    replacement.setAttribute('aria-expanded', 'false');
    oldButton.replaceWith(replacement);
    button = replacement;

    if (menu.nextElementSibling !== profile) actions.insertBefore(menu, profile);
    button.addEventListener('click', openDrawer);
    return true;
  }

  function ensureDrawer() {
    if (drawer) return;
    backdrop = document.createElement('div');
    backdrop.className = 'chat-notification-drawer-backdrop';
    backdrop.hidden = true;

    drawer = document.createElement('aside');
    drawer.className = 'chat-notification-drawer';
    drawer.id = 'chatNotificationDrawer';
    drawer.hidden = true;
    drawer.setAttribute('aria-label', 'Activity Center');
    drawer.innerHTML = `
      <header class="chat-notification-drawer-head">
        <div><small>Stonefellow</small><strong>Activity Center</strong></div>
        <button type="button" data-notification-drawer-close aria-label="Close Activity Center">×</button>
      </header>
      <nav class="chat-notification-tabs" role="tablist" aria-label="Activity Center sections">
        <button type="button" data-notification-tab="notifications" class="active">Activity <em data-notification-tab-count hidden></em></button>
        <button type="button" data-notification-tab="brain">Agent Brain</button>
        <button type="button" data-notification-tab="history">History</button>
        <button type="button" data-notification-tab="eyes">Agent Eyes</button>
      </nav>
      <div id="chatActivityPanel" class="chat-notification-drawer-body" role="tabpanel" data-notification-drawer-body></div>`;
    document.body.append(backdrop, drawer);

    backdrop.addEventListener('click', closeDrawer);
    drawer.querySelector('[data-notification-drawer-close]')?.addEventListener('click', closeDrawer);
    drawer.addEventListener('click', handleDrawerClick);
    drawer.addEventListener('toggle', event => {
      const key = event.target.dataset?.activityDetails;
      if (!key || !event.target.isConnected) return;
      if (event.target.open) activityDetails.add(key);
      else activityDetails.delete(key);
    },true);
    drawer.querySelectorAll('[data-notification-tab]').forEach(tab=>{tab.setAttribute('role','tab');tab.id='chatActivityTab-'+tab.dataset.notificationTab;tab.setAttribute('aria-controls','chatActivityPanel');});
    drawer.querySelector('.chat-notification-tabs').addEventListener('keydown',event=>{
      const tabs=Array.from(drawer.querySelectorAll('[data-notification-tab]')),index=tabs.indexOf(event.target);
      if(index<0||!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
      event.preventDefault();const next=event.key==='Home'?0:event.key==='End'?tabs.length-1:(index+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;
      selectActivityTab(tabs[next].dataset.notificationTab);
      tabs[next].focus();
    });
  }

  function activitySourceUrl(value) {
    const path = String(value || '');
    if (!path.startsWith('/') || path.startsWith('//') || path.includes('\\')) return '';
    try {
      const target = new URL(path, location.origin);
      return target.origin === location.origin && !target.username && !target.password
        ? target.pathname + target.search + target.hash : '';
    } catch (_error) {
      return '';
    }
  }

  // Limited readers returned a bounded sample. Only an unavailable reader
  // failed. Leave the server's complete flag intact for evidence checks.
  function activityCoverage(stream) {
    if(stream.complete!==false)return '';
    const labels={notifications:'Notifications',brain:'Agent Brain',history:'History',eyes:'Agent Eyes'};
    const names=value=>Object.keys(labels).filter(key=>stream.coverage?.[key]===value).map(key=>labels[key]).join(', ');
    const failed=names('unavailable'),limited=names('limited');
    const messages=[];
    if(failed)messages.push('Could not load activity from '+failed+'.');
    if(limited)messages.push('Showing a selection of activity from '+limited+'.');
    return '<p class="chat-activity-stream-status" role="status">'+(messages.join(' ')||'Some activity sources could not be checked.')+'</p>';
  }

  function activitySourceStatus(stream){
    const reasons={source_missing:'Source unavailable',access_restricted:'Access restricted',reader_error:'Read failed',
      storage_error:'Storage error',source_unverified:'Source could not be verified',more_items:'More activity available',scan_limit:'Scan limit reached'};
    const rows=Object.entries(sourceLabels).map(([key,name])=>{
      const info=stream.read_status?.[key];
      if(!info)return '';
      const when=checkedSources.get(key);
      const label=Object.hasOwn(reasons,info.reason)?reasons[info.reason]:
        info.state==='ready'?(info.rows?'Verified':'No recent activity'):'Unavailable';
      return '<li>'+name+' · '+label+(when?' · Last checked '+esc(new Date(when).toLocaleTimeString()):'')+'</li>';
    }).join('');
    return rows?'<details><summary>Activity sources</summary><ul>'+rows+'</ul></details>':'';
  }

  function activityStreamView() {
    const stream = state?.activity_stream;
    if (!stream || !Array.isArray(stream.items)) {
      return '<section class="chat-activity-section"><div class="chat-activity-empty" role="status">Processed activity is unavailable. Notification details are available below.</div></section>';
    }
    const labels = {needs_attention:'Needs attention',working:'Working',resolved:'Resolved',current:'Updated'};
    if(activityReadError){
      // Keep the prior same-scope snapshot visibly dated, with no stale links.
      return '<section class="chat-activity-section" data-activity-last-verified><strong>Last verified activity · '+
        esc(new Date(lastActivityRead).toLocaleTimeString())+'</strong><ul>'+
        stream.items.slice(0,12).map(item=>'<li>'+esc(item.title)+'</li>').join('')+'</ul></section>';
    }
    const items = stream.items.slice(0,12).filter(item => /^[a-f0-9]{64}$/.test(String(item.id || '')) && item.title);
    return `<section class="chat-activity-section chat-situation-stream" data-activity-stream>
      <div class="chat-activity-section-head"><div><strong>What’s happening</strong><span>Current situations and recent outcomes</span></div></div>
      ${activityCoverage(stream)}${activitySourceStatus(stream)}
      <div class="chat-situation-list">${items.length ? items.map(item => {
        const source = activitySourceUrl(item.source_url);
        const key = 'source:' + item.id;
        const sources = Array.isArray(item.sources) ? item.sources.slice(0,8) : [];
        return `<article class="chat-situation-card" data-activity-situation="${esc(item.id)}">
          <header><span class="chat-situation-state state-${esc(Object.hasOwn(labels,item.state) ? item.state : 'current')}">${esc(labels[item.state] || labels.current)}</span>
            <time datetime="${esc(item.updated_at || '')}">${esc(relative(item.updated_at))}</time></header>
          <strong>${esc(item.title)}</strong>${item.summary ? `<p>${esc(item.summary)}</p>` : ''}
          <footer><span>${esc(item.source_label || 'Saved activity')}</span>${source ? `<a href="${esc(source)}" data-activity-source>${esc(item.action_label || 'Open source')}</a>` : ''}</footer>
          ${sources.length ? `<details class="chat-situation-sources" data-activity-details="${esc(key)}"${activityDetails.has(key) ? ' open' : ''}>
            <summary>Source details</summary><ul>${sources.map(row => {
              const target = activitySourceUrl(row.url);
              return `<li>${target ? `<a href="${esc(target)}">${esc(row.label || 'Saved source')}</a>` : `<span>${esc(row.label || 'Saved source')}</span>`}
                ${row.occurred_at ? `<time datetime="${esc(row.occurred_at)}">${esc(relative(row.occurred_at))}</time>` : ''}</li>`;
            }).join('')}</ul></details>` : ''}
        </article>`;
      }).join('') : '<div class="chat-activity-empty">No recent situations in the sources checked.</div>'}</div>
    </section>`;
  }

  function notificationView() {
    const block = state?.notifications || {};
    const profileIds = new Set((profileAttention?.getState().items || []).map(item => item.notification_id));
    const items = Array.isArray(block.items) ? block.items.filter(item => item.source_type !== 'profile_event' && !profileIds.has(Number(item.id))) : [];
    const unread = Number(block.unread || 0);
    return `
      ${activityStreamView()}
      ${profileAttention?.view() || '<section class="chat-activity-inline-error">Profile attention is unavailable. Reload to retry.</section>'}
      <details class="chat-activity-section chat-activity-details" data-activity-details="notifications"${activityDetails.has('notifications') ? ' open' : ''}>
        <summary>Notification details${unread ? ` · ${unread} unread` : ''}</summary>
        <div class="chat-activity-section-head">
          <div><strong>Notifications</strong><span>${activityReadError ? 'Showing the last confirmed notification count' : unread ? `${unread} unread` : 'No unread notifications in the last complete read'}</span></div>
          ${unread ? '<button type="button" data-notification-mark-all>Mark other notifications read</button>' : ''}
        </div>
        <div class="chat-notification-list">
          ${items.length ? items.map(item => `
            <article class="chat-notification-item${Number(item.is_read || 0) ? '' : ' unread'}" data-notification-id="${Number(item.id || 0)}">
              <span class="chat-notification-dot" aria-hidden="true"></span>
              <div>
                <strong>${esc(item.title || 'Notification')}</strong>
                ${item.body ? `<p>${esc(item.body)}</p>` : ''}
                <small>${esc(relative(item.created_at))}${item.type ? ` · ${esc(String(item.type).replaceAll('_',' '))}` : ''}</small>
              </div>
              ${item.source_type === 'profile_event' ? '<small>Profile source · review in Profile attention</small>' : activitySourceUrl(item.target_url) ? `<a href="${esc(activitySourceUrl(item.target_url))}" data-notification-open>Open</a>` : (!Number(item.is_read || 0) ? '<button type="button" data-notification-read>Read</button>' : '')}
            </article>`).join('') : '<div class="chat-activity-empty">No notifications yet.</div>'}
        </div>
      </details>
      <details class="chat-activity-section chat-activity-details" data-activity-details="missions"${activityDetails.has('missions') ? ' open' : ''}>
        <summary>Mission activity</summary><section data-mission-notices></section>
      </details>`;
  }

  function brainMetric(label, value, detail = '') {
    return `<article class="chat-brain-metric"><strong>${esc(value)}</strong><span>${esc(label)}</span>${detail ? `<small>${esc(detail)}</small>` : ''}</article>`;
  }

  function brainPriorityMovement(priority) {
    const movement = String(priority?.movement || 'same');
    const delta = Number(priority?.score_delta || 0);
    if (movement === 'new') return 'New this cycle';
    if (movement === 'up') return `Moved up · ${delta > 0 ? '+' : ''}${Math.round(delta * 100)}% score`;
    if (movement === 'down') return `Moved down · ${Math.round(delta * 100)}% score`;
    return `${delta > 0 ? '+' : ''}${Math.round(delta * 100)}% vs prior cycle`;
  }

  function brainPriorityCard(priority) {
    const finalOutcomes = ['successful','resolved','unsuccessful','ignored'];
    const outcome = String(priority?.outcome || '');
    const closed = finalOutcomes.includes(outcome);
    const hash = String(priority?.outcome_hash || '');
    const canClose = /^[a-f0-9]{40}$/.test(hash) && !closed;
    const source = String(priority?.source || 'agent_brain').replaceAll('_', ' ');
    const score = Math.max(0, Math.min(100, Math.round(Number(priority?.score || 0) * 100)));
    const factor = Number(priority?.outcome_factor || 1).toFixed(2);
    const outcomeStatus = closed
      ? `<div class="chat-brain-priority-outcome recorded"><strong>Recorded: ${esc(brainOutcomeLabel(outcome))}</strong><span>${priority.outcome_at ? esc(relative(priority.outcome_at)) : 'Saved to Brain learning'}</span></div>`
      : outcome === 'acted'
        ? '<div class="chat-brain-priority-outcome"><strong>In progress</strong><span>Record the final result when you know it.</span></div>'
        : '';
    const controls = canClose ? `
      <div class="chat-brain-priority-actions" aria-label="Record outcome for ${esc(priority.title || 'Agent Brain priority')}">
        <button type="button" data-brain-outcome="successful" data-brain-outcome-hash="${esc(hash)}">Worked</button>
        <button type="button" data-brain-outcome="resolved" data-brain-outcome-hash="${esc(hash)}">Resolved</button>
        <button type="button" data-brain-outcome="unsuccessful" data-brain-outcome-hash="${esc(hash)}">Didn't work</button>
        <button type="button" data-brain-outcome="ignored" data-brain-outcome-hash="${esc(hash)}">Ignore</button>
      </div>` : (!closed && hash === '' ? '<small class="chat-brain-priority-unavailable">Outcome controls are unavailable for this priority type.</small>' : '');

    return `<article class="chat-brain-priority${closed ? ' closed' : ''}">
      <header><span>#${Math.max(1, Number(priority?.rank || 1))}</span><div><strong>${esc(priority?.title || 'Agent Brain priority')}</strong><small>${esc(source)} · score ${score}% · learned factor ${esc(factor)}</small></div><em class="risk-${esc(priority?.risk_level || 'low')}">${esc(priority?.risk_level || 'low')} risk</em></header>
      ${priority?.reason ? `<p>${esc(priority.reason)}</p>` : ''}
      <footer><span>${esc(brainPriorityMovement(priority))}${priority?.requires_approval ? ' · approval required' : ''}</span>${priority?.url ? `<a href="${esc(priority.url)}">Open</a>` : ''}</footer>
      ${outcomeStatus}
      ${controls}
    </article>`;
  }

  function mainFeedPriorities() {
    return Array.isArray(state?.brain?.priorities) ? state.brain.priorities : [];
  }

  function mainFeedBrainPriorityMessage(priorities) {
    const titles = priorities
      .map(priority => String(priority?.title || '').trim())
      .filter(Boolean);
    if (!titles.length) return null;
    const messages = [...document.querySelectorAll('#chatThread .message.assistant')].reverse();
    return messages.find(message => {
      const text = String(message.querySelector('.message-text')?.textContent || '').trim();
      if (!text.startsWith('Agent Brain priority update')) return false;
      return titles.some(title => text.includes(title));
    }) || null;
  }

  function syncMainFeedBrainOutcomeControls() {
    mainFeedSyncQueued = false;
    const priorities = mainFeedPriorities();
    const targetMessage = mainFeedBrainPriorityMessage(priorities);
    document.querySelectorAll('#chatThread .chat-main-feed-brain-outcomes').forEach(node => {
      if (!targetMessage || !targetMessage.contains(node)) node.remove();
    });
    if (!targetMessage) return;

    const messageText = String(targetMessage.querySelector('.message-text')?.textContent || '');
    const matched = priorities
      .filter(priority => {
        const title = String(priority?.title || '').trim();
        return title !== '' && messageText.includes(title);
      })
      .slice(0, 3);
    if (!matched.length) return;

    const signature = matched.map(priority => [
      String(priority?.outcome_hash || ''),
      String(priority?.outcome || ''),
      Number(priority?.rank || 0),
      Number(priority?.score || 0)
    ].join(':')).join('|');
    const body = targetMessage.querySelector('.message-body') || targetMessage;
    let container = body.querySelector(':scope > .chat-main-feed-brain-outcomes');
    if (container?.dataset.brainOutcomeSignature === signature) return;
    if (!container) {
      container = document.createElement('section');
      container.className = 'chat-main-feed-brain-outcomes chat-activity-section';
      const sources = body.querySelector(':scope > .message-sources');
      if (sources) body.insertBefore(container, sources);
      else body.appendChild(container);
    }
    container.dataset.brainOutcomeSignature = signature;
    container.innerHTML = `
      <div class="chat-activity-section-head">
        <div><strong>Record the result</strong><span>Teach Agent Brain what actually happened.</span></div>
      </div>
      <div class="chat-brain-priority-list">${matched.map(brainPriorityCard).join('')}</div>`;
  }

  function scheduleMainFeedBrainOutcomeSync() {
    if (mainFeedSyncQueued) return;
    mainFeedSyncQueued = true;
    queueMicrotask(syncMainFeedBrainOutcomeControls);
  }

  async function recordMainFeedBrainOutcome(hash, outcome, buttonNode) {
    if (mainFeedOutcomeBusy) return;
    if (!/^[a-f0-9]{40}$/.test(hash) || !['successful','resolved','unsuccessful','ignored'].includes(outcome)) return;
    mainFeedOutcomeBusy = true;
    const container = buttonNode?.closest('.chat-main-feed-brain-outcomes');
    const controls = container ? [...container.querySelectorAll('button[data-brain-outcome]')] : [];
    controls.forEach(control => { control.disabled = true; });
    container?.querySelector('.chat-activity-inline-error')?.remove();
    try {
      if (!await requestState('brain_outcome', {hash, outcome})) return;
      render();
      syncMainFeedBrainOutcomeControls();
    } catch (error) {
      if (container) {
        container.insertAdjacentHTML('afterbegin', `<div class="chat-activity-inline-error">${esc(error instanceof Error ? error.message : 'Could not record Brain outcome.')}</div>`);
      }
      controls.forEach(control => { control.disabled = false; });
    } finally {
      mainFeedOutcomeBusy = false;
    }
  }

  function handleMainFeedOutcomeClick(event) {
    const outcomeButton = event.target.closest('[data-brain-outcome]');
    if (!outcomeButton || !outcomeButton.closest('.chat-main-feed-brain-outcomes')) return;
    event.preventDefault();
    const hash = String(outcomeButton.dataset.brainOutcomeHash || '');
    const outcome = String(outcomeButton.dataset.brainOutcome || '');
    void recordMainFeedBrainOutcome(hash, outcome, outcomeButton);
  }

  function observeMainFeedBrainPriorities() {
    const thread = document.getElementById('chatThread');
    if (!thread) return;
    thread.addEventListener('click', handleMainFeedOutcomeClick);
    mainFeedObserver = new MutationObserver(records => {
      let cognitiveMessageAdded = false;
      for (const record of records) {
        for (const node of record.addedNodes) {
          if (!(node instanceof Element)) continue;
          const texts = [];
          if (node.matches('.message-text')) texts.push(node);
          node.querySelectorAll?.('.message-text').forEach(textNode => texts.push(textNode));
          if (texts.some(textNode => String(textNode.textContent || '').trim().startsWith('Agent Brain priority update'))) {
            cognitiveMessageAdded = true;
            break;
          }
        }
        if (cognitiveMessageAdded) break;
      }
      if (cognitiveMessageAdded) {
        if (mainFeedRefreshTimer) window.clearTimeout(mainFeedRefreshTimer);
        mainFeedRefreshTimer = window.setTimeout(() => {
          mainFeedRefreshTimer = 0;
          void refresh(false);
        }, 80);
        return;
      }
      scheduleMainFeedBrainOutcomeSync();
    });
    mainFeedObserver.observe(thread, {childList:true, subtree:true});
    scheduleMainFeedBrainOutcomeSync();
  }

  function brainView() {
    const brain = state?.brain || {};
    if (brain.enabled === false) {
      return '<section class="chat-activity-section"><div class="chat-activity-empty">Saved Brain memory is unavailable for this account.</div></section>';
    }
    const activity = brain.activity || {};
    const priorities = Array.isArray(brain.priorities) ? brain.priorities : [];
    const operations = Array.isArray(brain.operations) ? brain.operations : [];
    const events = Array.isArray(brain.events) ? brain.events : [];
    const recent = Array.isArray(brain.recent) ? brain.recent : [];
    const themes = Array.isArray(brain.themes) ? brain.themes : [];
    const working = brain.working_context || {};
    const turn = brain.turn_state || {};
    const continuity = brain.continuity || {};
    const followthrough = brain.followthrough || {};
    const supervision = brain.supervision || {};
    const autonomy = brain.autonomy || {};
    const portfolio = brain.portfolio || {};
    const portfolioItems = Array.isArray(portfolio.items) ? portfolio.items : [];
    const forecast = brain.forecast || {};
    const forecastItems = Array.isArray(forecast.items) ? forecast.items : [];
    const optimization = brain.optimization || {};
    const optimizationItems = Array.isArray(optimization.items) ? optimization.items : [];
    const optimizationScenarios = Array.isArray(optimization.scenarios) ? optimization.scenarios : [];
    const resourceBudget = brain.resource_budget || {};
    const resourceReservations = Array.isArray(resourceBudget.reservations) ? resourceBudget.reservations : [];
    const resourceExecutors = resourceBudget.executors || {};
    const replanning = brain.replanning || {};
    const replanIssues = Array.isArray(replanning.issues) ? replanning.issues : [];
    const replanChanges = Array.isArray(replanning.changes) ? replanning.changes : [];
    const commitmentProtection = brain.commitment_protection || {};
    const protectedCommitments = Array.isArray(commitmentProtection.commitments) ? commitmentProtection.commitments : [];
    const economics = brain.economics || {};
    const economicsGoals = Array.isArray(economics.goals) ? economics.goals : [];
    const economicsUsage = economics.usage || {};
    const economicsQuota = economics.quota || {};
    const budgetGovernance = brain.budget_governance || {};
    const budgetPolicies = Array.isArray(budgetGovernance.policies) ? budgetGovernance.policies : [];
    const budgetHeldGoals = Array.isArray(budgetGovernance.held_goals) ? budgetGovernance.held_goals : [];
    const valueRoi = brain.value_roi || {};
    const valueGoals = Array.isArray(valueRoi.goals) ? valueRoi.goals : [];
    const valueProfiles = Array.isArray(valueRoi.profiles) ? valueRoi.profiles : [];
    const decisionCalibration = brain.decision_calibration || {};
    const decisionFactors = decisionCalibration.calibration || {};
    const decisionAccuracy = decisionCalibration.accuracy || {};
    const decisionRecent = Array.isArray(decisionCalibration.recent) ? decisionCalibration.recent : [];
    const unifiedCurrentStatePresentation = brain.current_state_presentation || {};
    const autonomyItems = Array.isArray(autonomy.items) ? autonomy.items : [];
    const supervisionIssues = Array.isArray(supervision.issues) ? supervision.issues : [];
    const supervisionByRef = new Map(supervisionIssues.map(item => [String(item.continuity_ref || ''), item]));
    const followthroughItems = Array.isArray(followthrough.items) ? followthrough.items : [];
    const followthroughByRef = new Map(followthroughItems.map(item => [String(item.continuity_ref || ''), item]));
    const continuityItems = Array.isArray(continuity.items) ? continuity.items : [];
    const continuityFocus = continuity.focus || {};
    const counts = working.counts || {};
    const budget = working.attention?.budget || {};
    const currentState = stateLabel(activity.state || 'idle');
    const namespace = String(working.agent_namespace || brain.namespace || 'system');
    const namespaceLabel = namespace === 'system' ? 'System Agent' : `Agent ${namespace.replace('agent:','')}`;
    const attentionLabel = Number.isFinite(Number(budget.limit))
      ? `${Math.max(0, Number(budget.limit || 0) - Number(budget.used || 0))} of ${Number(budget.limit || 0)} interruption slots available`
      : 'Attention budget unavailable';
    const turnType = String(turn.turn_type || '');
    const turnStatus = String(turn.status || '');
    const turnTypeLabel = ({
      answer:'Answer',
      ask_user:'Waiting for you',
      present_update:'Progress update',
      propose_action:'Proposed action',
      request_approval:'Needs approval',
      execute_authorized_action:'Authorized action',
      remain_silent:'Quiet'
    }[turnType] || turnType.replaceAll('_',' ') || 'No recorded turn');
    const turnStatusLabel = ({
      completed:'Completed',
      needs_input:'Waiting for you',
      approval_required:'Needs your approval',
      action_proposed:'Action proposed',
      suppressed:'Quiet'
    }[turnStatus] || turnStatus.replaceAll('_',' ') || 'No status');
    const continuityStateLabel = value => ({
      needs_approval:'Needs approval',
      needs_user:'Waiting for you',
      repair_needed:'Repair needed',
      blocked:'Blocked',
      working:'Working',
      ready:'Ready',
      needs_planning:'Needs planning',
      verifying:'Verifying',
      needs_review:'Needs review',
      planned:'Planned',
      scheduled:'Scheduled',
      tracking:'Tracking',
      paused:'Paused'
    }[String(value || '')] || String(value || '').replaceAll('_',' ') || 'Open');

    return `
      <section class="chat-activity-section chat-brain-overview">
        <div class="chat-brain-status ${esc(String(activity.state || 'idle'))}">
          <span></span>
          <div><small>Chat session state</small><strong>${esc(currentState)}</strong><p>${esc(activity.task_title || 'Agent Chat')}</p></div>
          <em>${esc(activity.surface || 'chat')}</em>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Memories', Number(brain.memory_count || counts.durable_memories || 0))}
          ${brainMetric('Archived messages', Number(brain.archive_count || 0))}
          ${brainMetric('Episodic threads', Number(counts.episodic_threads || 0))}
          ${brainMetric('Priorities', Number(counts.priorities || priorities.length))}
        </div>
      </section>

      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Working Context</strong><span>v24.20 assembles one bounded, authorized context set for each Agent turn.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Agent scope', namespaceLabel)}
          ${brainMetric('Context limit', `${Number(working.limits?.max_items || 28)} items`, 'Ephemeral; not stored')}
          ${brainMetric('Attention', attentionLabel)}
        </div>
      </section>

      ${turnType ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Current Turn</strong><span>v24.30 observable orchestration state — no hidden model reasoning.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Turn', turnTypeLabel)}
          ${brainMetric('State', turnStatusLabel)}
          ${brainMetric('Relevant context', `${Number(turn.context_item_count || 0)} items`)}
        </div>
        ${turn.task_ref || turn.goal_ref || turn.context_key ? `<div class="chat-brain-memory-list"><article><span>Continuity</span><strong>${esc(turn.task_ref || turn.goal_ref || turn.context_key || 'Active work')}</strong><p>${esc(turn.goal_ref ? `Goal: ${turn.goal_ref}` : turn.context_key || '')}</p><small>${esc(relative(turn.created_at))}</small></article></div>` : ''}
      </section>` : ''}

      ${continuityItems.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Open Work</strong><span>v24.40 resumes existing goals, tasks, workflows and commitments instead of creating duplicates.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Open items', Number(continuity.open_count || continuityItems.length))}
          ${brainMetric('Waiting on you', Number(continuity.waiting_for_user || 0))}
          ${brainMetric('Cross-surface', Number(followthrough.counts?.cross_surface || 0))}
          ${brainMetric('Supervision', Number(supervision.counts?.critical || 0) + Number(supervision.counts?.high || 0))}
          ${brainMetric('Autonomous goals', Number(autonomy.counts?.autonomous || 0))}
          ${brainMetric('Focus', continuityStateLabel(continuityFocus.state || ''))}
        </div>
        <div class="chat-brain-memory-list">
          ${continuityItems.map(item => {
            const handoff = followthroughByRef.get(String(item.ref || '')) || {};
            const supervised = supervisionByRef.get(String(item.ref || '')) || {};
            const source = String(handoff.source_surface || '').replaceAll('_',' ');
            const target = String(handoff.target_surface || '').replaceAll('_',' ');
            const handoffState = String(handoff.handoff_status || '').replaceAll('_',' ');
            return `<article>
              <span>${esc(continuityStateLabel(item.state))}</span>
              <strong>${esc(item.title || item.ref || 'Open work')}</strong>
              <p>${esc(item.summary || item.resume_action || '')}</p>
              <small>${esc(String(item.kind || '').replaceAll('_',' '))}${item.blocked_by ? ` · ${Number(item.blocked_by)} blocker${Number(item.blocked_by) === 1 ? '' : 's'}` : ''}${source && target ? ` · ${esc(source)} → ${esc(target)}` : ''}${handoffState ? ` · ${esc(handoffState)}` : ''}${supervised.health_state ? ` · ${esc(String(supervised.health_state).replaceAll('_',' '))}` : ''}</small>
            </article>`;
          }).join('')}
        </div>
      </section>` : ''}

      ${supervisionIssues.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Work Supervision</strong><span>v24.60 monitors stalls, failures, dependencies and verification without bypassing execution or approval controls.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Critical', Number(supervision.counts?.critical || 0))}
          ${brainMetric('High', Number(supervision.counts?.high || 0))}
          ${brainMetric('Needs you', Number(supervision.counts?.requires_user || 0))}
          ${brainMetric('Auto-reconcile', Number(supervision.counts?.auto_reconcile || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${supervisionIssues.map(issue => `<article>
            <span>${esc(String(issue.severity || 'info'))}</span>
            <strong>${esc(issue.title || issue.continuity_ref || 'Supervised work')}</strong>
            <p>${esc(issue.reason || '')}</p>
            <small>${esc(String(issue.health_state || '').replaceAll('_',' '))}${issue.supervisor_action ? ` · ${esc(String(issue.supervisor_action).replaceAll('_',' '))}` : ''}${issue.auto_reconcile ? ' · governed auto-reconcile' : ''}</small>
          </article>`).join('')}
        </div>
      </section>` : ''}

      ${protectedCommitments.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Commitment Protection</strong><span>v25.40 unifies canonical goal, meeting, and Agent Brain commitments; it protects ordering without changing deadlines, executors, approvals, or verified completion authority.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Protected', Number(commitmentProtection.counts?.protected || 0))}
          ${brainMetric('At risk', Number(commitmentProtection.counts?.at_risk || 0))}
          ${brainMetric('Waiting on you', Number(commitmentProtection.counts?.needs_user || 0))}
          ${brainMetric('Conflicts', Number(commitmentProtection.counts?.conflicts || 0))}
          ${brainMetric('Verified complete', Number(commitmentProtection.counts?.verified_complete || 0))}
          ${brainMetric('Meeting commitments', Number(commitmentProtection.counts?.meetings || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${protectedCommitments.map(item => `<article>
            <span>${esc(String(item.deadline_state || item.status || 'protected').replaceAll('_',' '))} · ${esc(String(item.source_kind || 'commitment').replaceAll('_',' '))}</span>
            <strong>${esc(item.title || item.key || 'Commitment')}</strong>
            <p>${esc(item.summary || '')}</p>
            <small>Protection ${Number(item.protection_score || 0).toFixed(2)}${item.due_at ? ` · due ${esc(item.due_at)}` : ''}${item.conflict_code ? ` · ${esc(String(item.conflict_code).replaceAll('_',' '))}` : ''}${item.requires_user ? ' · needs user/approval' : ''}${item.verified_complete ? ' · verified complete' : ''}</small>
          </article>`).join('')}
        </div>
      </section>` : ''}

      ${budgetGovernance.configured ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Budget Governance</strong><span>v25.60 applies only explicit user-created AI budget policies. Hard policies can hold new autonomous Cloud work; subscription/token charging and Phase 19 execution remain canonical.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Policies', Number(budgetGovernance.counts?.policies || budgetPolicies.length))}
          ${brainMetric('Hard policies', Number(budgetGovernance.counts?.hard_policies || 0))}
          ${brainMetric('Held goals', Number(budgetGovernance.counts?.held_goals || budgetHeldGoals.length))}
          ${brainMetric('Commitment conflicts', Number(budgetGovernance.counts?.commitment_conflicts || 0))}
          ${brainMetric('Active overrides', Number(budgetGovernance.counts?.active_overrides || 0))}
        </div>
        ${budgetPolicies.length ? `<div class="chat-brain-memory-list">
          ${budgetPolicies.map(row => {
            const policy = row.policy || {};
            const usage = row.usage || {};
            const state = String(row.state?.state || 'healthy').replaceAll('_',' ');
            const costLimit = policy.cost_limit_micros === null || policy.cost_limit_micros === undefined ? 'no cost cap' : '$' + (Number(policy.cost_limit_micros) / 1000000).toFixed(2) + ' cap';
            const tokenLimit = policy.token_limit === null || policy.token_limit === undefined ? 'no token cap' : Number(policy.token_limit).toLocaleString() + ' token cap';
            const usedCost = '$' + (Number(usage.known_cost_micros || 0) / 1000000).toFixed(2);
            return `<article>
              <span>${esc(state)} · ${esc(String(policy.enforcement_mode || 'soft'))} · ${esc(String(policy.period_kind || 'monthly'))}</span>
              <strong>${esc(policy.label || 'AI budget')}</strong>
              <p>${usedCost} est. used · ${Number(usage.cloud_tokens_charged || 0).toLocaleString()} cloud tokens</p>
              <small>${esc(costLimit)} · ${esc(tokenLimit)} · ${Number(row.held_goal_ids?.length || 0)} held · projected remaining $${(Number(row.projected_remaining_cost_micros || 0) / 1000000).toFixed(2)} / ${Number(row.projected_remaining_tokens || 0).toLocaleString()} tokens</small>
            </article>`;
          }).join('')}
        </div>` : ''}
        <div class="chat-activity-section-head"><a href="${esc(budgetGovernance.manage_url || '/budget-governance.php')}">Manage Budget Governance ↗</a></div>
      </section>` : ''}
      ${valueRoi.configured ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Outcome Value & ROI</strong><span>v25.70 uses explicit user value plus canonical outcome evidence. Dollars are never inferred; non-USD value is not silently converted against USD AI cost.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Value profiles', Number(valueRoi.counts?.profiles || valueProfiles.length))}
          ${brainMetric('Verified outcomes', Number(valueRoi.counts?.verified_outcomes || 0))}
          ${brainMetric('Value at risk', Number(valueRoi.counts?.value_at_risk || 0))}
          ${brainMetric('Planning adjusted', Number(valueRoi.counts?.planning_adjusted || 0))}
          ${brainMetric('Ambiguous inheritance', Number(valueRoi.counts?.ambiguous_goals || 0))}
        </div>
        ${valueGoals.length ? `<div class="chat-brain-memory-list">
          ${valueGoals.map(row => {
            const profile = row.profile || {};
            const realization = row.realization || {};
            const money = String(profile.value_kind || '') === 'money';
            const expected = money ? `${esc(profile.currency || '')} ${(Number(profile.expected_value_micros || 0) / 1000000).toFixed(2)}` : `${Number(profile.expected_score || 0)}/100 score`;
            const realized = realization.verified ? (money ? `${esc(realization.currency || profile.currency || '')} ${(Number(realization.value_micros || 0) / 1000000).toFixed(2)}` : `${Number(realization.score_value || 0)}/100 score`) : 'not verified';
            const roi = row.expected_roi_percent === null || row.expected_roi_percent === undefined ? 'ROI unavailable' : `${Number(row.expected_roi_percent).toFixed(1)}% expected AI-cost ROI`;
            return `<article>
              <span>${row.value_at_risk ? 'value at risk · ' : ''}${esc(String(row.profile_source || 'goal'))}${row.commitment_protected ? ' · commitment protected' : ''}${row.budget_hard_hold ? ' · budget held' : ''}</span>
              <strong>${esc(row.title || profile.label || ('Goal #' + Number(row.goal_id || 0)))}</strong>
              <p>Expected ${expected} · realized ${realized}</p>
              <small>${esc(roi)} · est. AI cost ${row.expected_total_cost_micros === null || row.expected_total_cost_micros === undefined ? 'unknown' : '$' + (Number(row.expected_total_cost_micros) / 1000000).toFixed(4)} · adjustment ${Number(row.planning_adjustment || 0).toFixed(3)}</small>
            </article>`;
          }).join('')}
        </div>` : ''}
        <div class="chat-activity-section-head"><a href="${esc(valueRoi.manage_url || '/outcome-value.php')}">Manage Outcome Value ↗</a></div>
      </section>` : ''}
      ${unifiedCurrentStatePresentation.title ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Unified Current State</strong><span>v25.90 user-facing state is produced by the presentation firewall; raw event payloads and internal reasoning are not rendered here.</span></div>
        </div>
        <div class="chat-brain-memory-list">
          <article>
            <span>${esc(unifiedCurrentStatePresentation.status || 'current')}</span>
            <strong>${esc(unifiedCurrentStatePresentation.title || 'Current state')}</strong>
            <p>${esc(unifiedCurrentStatePresentation.summary || '')}</p>
            ${unifiedCurrentStatePresentation.next_action ? `<small>${esc(unifiedCurrentStatePresentation.next_action)}</small>` : ''}
          </article>
        </div>
      </section>` : ''}
      ${decisionCalibration.ready ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Portfolio Decision Calibration</strong><span>v25.80 compares prior numeric portfolio decisions with later canonical outcomes. It keeps raw estimates, requires five independent evidence units per factor, and cannot change execution authority.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Settled goals', Number(decisionAccuracy.settled_goals || 0))}
          ${brainMetric('Forecast window hit', decisionAccuracy.forecast_window_hit_rate === null || decisionAccuracy.forecast_window_hit_rate === undefined ? 'n/a' : (Number(decisionAccuracy.forecast_window_hit_rate) * 100).toFixed(0) + '%')}
          ${brainMetric('Cloud forecast factor', Number(decisionFactors.forecast?.cloud?.factor || 1).toFixed(2) + '×')}
          ${brainMetric('Cloud cost factor', Number(decisionFactors.cost?.cloud?.factor || 1).toFixed(2) + '×')}
          ${brainMetric('Cloud token factor', Number(decisionFactors.tokens?.cloud?.factor || 1).toFixed(2) + '×')}
          ${brainMetric('Value reliability', Number(decisionFactors.value?.money?.factor || 1).toFixed(2) + '×')}
        </div>
        ${decisionRecent.length ? `<div class="chat-brain-memory-list">
          ${decisionRecent.slice(0,6).map(row => {
            const settled = !!row.settled_at;
            const err = row.forecast_error_seconds === null || row.forecast_error_seconds === undefined ? 'pending' : `${Math.round(Math.abs(Number(row.forecast_error_seconds)) / 3600)}h forecast error`;
            const meta = (() => { try { return JSON.parse(row.metadata_json || '{}'); } catch (_) { return {}; } })();
            return `<article>
              <span>${settled ? 'settled' : 'open'} · ${esc(row.executor || 'cloud')} · goal #${Number(row.goal_id || 0)}</span>
              <strong>${esc(meta.title || ('Goal #' + Number(row.goal_id || 0)))}</strong>
              <p>${esc(err)}${row.forecast_window_hit === null || row.forecast_window_hit === undefined ? '' : (Number(row.forecast_window_hit) ? ' · inside calibrated window' : ' · outside calibrated window')}</p>
              <small>forecast ×${Number(row.forecast_calibration_factor || 1).toFixed(2)} · cost ×${Number(row.cost_calibration_factor || 1).toFixed(2)} · token ×${Number(row.token_calibration_factor || 1).toFixed(2)} · value ×${Number(row.value_reliability_factor || 1).toFixed(2)}</small>
            </article>`;
          }).join('')}
        </div>` : ''}
        <div class="chat-activity-section-head"><a href="${esc(decisionCalibration.manage_url || '/decision-calibration.php')}">Decision Calibration Details ↗</a></div>
      </section>` : ''}
      ${(economicsUsage.available || economicsQuota.available || economicsGoals.length) ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Cost & Resource Economics</strong><span>v25.50 reads canonical AI usage and configured rate estimates plus token balance. Estimated cost is ledger-derived, not an invoice; unknown pricing is never treated as zero, and economics cannot override commitments or execution authority.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('30d est. cost', '$' + (Number(economicsUsage.known_cost_micros || 0) / 1000000).toFixed(Number(economicsUsage.known_cost_micros || 0) > 0 && Number(economicsUsage.known_cost_micros || 0) < 10000 ? 4 : 2))}
          ${brainMetric('Unknown pricing', Number(economicsUsage.unknown_cost_requests || 0) + ' request(s)')}
          ${brainMetric('30d tokens', Number(economicsUsage.total_tokens || 0).toLocaleString())}
          ${brainMetric('Cloud tokens charged', Number(economicsUsage.cloud_tokens_charged || 0).toLocaleString())}
          ${brainMetric('Quota state', String(economicsQuota.state || 'unavailable').replaceAll('_',' '))}
          ${brainMetric('Remaining', economicsQuota.unlimited ? 'Unlimited' : Number(economicsQuota.remaining || 0).toLocaleString() + ' tokens')}
        </div>
        ${economicsGoals.length ? `<div class="chat-brain-memory-list">
          ${economicsGoals.map(item => {
            const micros = Number(item.attributed_known_cost_micros || 0);
            const cost = '$' + (micros / 1000000).toFixed(micros > 0 && micros < 10000 ? 4 : 2);
            const adjustment = Number(item.planning_adjustment || 0);
            return `<article>
              <span>${esc(String(item.recommendation || 'neutral').replaceAll('_',' '))} · ${esc(item.executor || 'cloud')}</span>
              <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
              <p>${cost} attributed estimated cost${Number(item.unknown_cost_requests || 0) ? ` · ${Number(item.unknown_cost_requests || 0)} unknown-priced request(s)` : ''}</p>
              <small>${item.cost_known ? `relative cost ${Number(item.relative_cost_index || 0).toFixed(2)}× cloud average` : 'no priced run evidence'} · adjustment ${adjustment >= 0 ? '+' : ''}${adjustment.toFixed(3)}${item.commitment_exempt ? ' · commitment exempt' : ''} · shared runs proportionally attributed</small>
            </article>`;
          }).join('')}
        </div>` : ''}
      </section>` : ''}
      ${replanning.health && replanning.health !== 'unavailable' ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Portfolio Replanning</strong><span>v25.30 detects plan drift and applies bounded autonomous recovery ordering without changing executors, approvals, or Phase 19 execution authority.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Plan health', String(replanning.health || 'healthy').replaceAll('_',' '))}
          ${brainMetric('Issues', Number(replanning.counts?.issues || replanIssues.length))}
          ${brainMetric('Rank changes', Number(replanning.counts?.changes || replanChanges.length))}
          ${brainMetric('Deadline threats', Number(replanning.counts?.deadline_threats || 0))}
          ${brainMetric('Capacity loss', Number(replanning.counts?.capacity_loss || 0))}
        </div>
        ${replanChanges.length ? `<div class="chat-brain-memory-list">
          ${replanChanges.map(item => `<article>
            <span>${esc(String(item.action || 'keep_plan').replaceAll('_',' '))}</span>
            <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
            <p>Rank ${Number(item.from_rank || 0)} → ${Number(item.to_rank || 0)}</p>
            <small>${esc((Array.isArray(item.reason_codes) ? item.reason_codes : []).join(', ').replaceAll('_',' ') || 'bounded recovery ordering')} · autonomous only</small>
          </article>`).join('')}
        </div>` : (replanIssues.length ? `<div class="chat-brain-memory-list">
          ${replanIssues.map(item => `<article>
            <span>${esc(String(item.recommended_action || 'review').replaceAll('_',' '))}</span>
            <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
            <p>${esc((Array.isArray(item.issue_codes) ? item.issue_codes : []).join(', ').replaceAll('_',' '))}</p>
            <small>${item.requires_user ? 'Requires user/approval' : 'Recovery overlay only'} · ${esc(item.executor || 'cloud')}</small>
          </article>`).join('')}
        </div>` : '')}
      </section>` : ''}

      ${resourceReservations.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Capacity Reservations</strong><span>v25.20 protects bounded autonomous admission capacity around important deadlines without creating worker leases or replacing Phase 19.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Active', Number(resourceBudget.counts?.active || 0))}
          ${brainMetric('Planned', Number(resourceBudget.counts?.planned || 0))}
          ${brainMetric('Conditional', Number(resourceBudget.counts?.conditional || 0))}
          ${brainMetric('Cloud reserved', Number(resourceExecutors.cloud?.active_reserved_slots || 0))}
          ${brainMetric('HomeServer reserved', Number(resourceExecutors.homeserver?.active_reserved_slots || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${resourceReservations.map(item => `<article>
            <span>${esc(String(item.reservation_state || 'planned').replaceAll('_',' '))} · ${esc(item.executor || 'cloud')}</span>
            <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
            <p>Reserved ${esc(item.reserved_from || 'unknown')} → ${esc(item.reserved_until || 'unknown')}</p>
            <small>Score ${Number(item.reservation_score || 0).toFixed(2)} · target ${esc(item.target_date || 'none')} · admission only</small>
          </article>`).join('')}
        </div>
      </section>` : ''}

      ${optimizationItems.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Strategic Portfolio Optimization</strong><span>v25.10 compares bounded portfolio strategies and advises v24.90 sequencing without changing admission, executors, approvals or Phase 19 execution.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Recommended', String(optimization.recommended_strategy || 'balanced').replaceAll('_',' '))}
          ${brainMetric('Strategies', Number(optimization.counts?.strategies || optimizationScenarios.length))}
          ${brainMetric('Goals', Number(optimization.counts?.goals || optimizationItems.length))}
          ${brainMetric('Deadline risk', Number(optimization.counts?.projected_deadline_risk || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${optimizationScenarios.map(scenario => {
            const metrics = scenario.metrics || {};
            return `<article>
              <span>${esc(String(scenario.strategy || 'balanced').replaceAll('_',' '))}</span>
              <strong>${Number(metrics.deadline_risk_count || 0)} deadline risk · ${Number(metrics.total_lateness_seconds || 0)}s lateness</strong>
              <p>Strategic value ${Number(metrics.strategic_value || 0).toFixed(2)} · dependency unlock ${Number(metrics.dependency_unlock_value || 0).toFixed(2)}</p>
              <small>Makespan ${Number(metrics.makespan_seconds || 0)}s · advisory only</small>
            </article>`;
          }).join('')}
        </div>
      </section>` : ''}

      ${forecastItems.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Portfolio Forecast</strong><span>v24.90 projects completion windows, deadline/capacity conflicts and adaptive sequencing without replacing v24.80 admission or Phase 19 execution.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Forecasted', Number(forecast.counts?.forecasted || 0))}
          ${brainMetric('Conflicts', Number(forecast.counts?.conflicts || 0))}
          ${brainMetric('Deadline risk', Number(forecast.counts?.deadline_risk || 0))}
          ${brainMetric('Capacity pressure', Number(forecast.counts?.capacity_pressure || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${forecastItems.map(item => `<article>
            <span>#${Number(item.sequence_rank || 0)} · ${esc(String(item.risk || 'on_track').replaceAll('_',' '))}</span>
            <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
            <p>${esc(item.executor || 'cloud')} · likely ${esc(item.likely_completion_at || 'unknown')}</p>
            <small>${esc(String(item.confidence?.label || 'low'))} confidence · latest ${esc(item.latest_completion_at || 'unknown')}</small>
          </article>`).join('')}
        </div>
      </section>` : ''}

      ${portfolioItems.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Portfolio Coordination</strong><span>v24.80 arbitrates autonomous goals against shared worker capacity, priorities, deadlines, dependencies and overlap.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Held', Number(portfolio.counts?.held || 0))}
          ${brainMetric('Claim admitted', Number(portfolio.counts?.claim_admitted || 0))}
          ${brainMetric('New objectives', Number(portfolio.counts?.materialize_admitted || 0))}
          ${brainMetric('Repairs', Number(portfolio.counts?.repair_admitted || 0))}
          ${brainMetric('Cloud free', Number(portfolio.capacity?.executors?.cloud?.free || 0))}
          ${brainMetric('HomeServer free', Number(portfolio.capacity?.executors?.homeserver?.free || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${portfolioItems.map(item => {
            const deps = Array.isArray(item.blocked_by_goal_ids) ? item.blocked_by_goal_ids.length : 0;
            const shared = Array.isArray(item.shared_objective_goal_ids) ? item.shared_objective_goal_ids.length : 0;
            const hold = String(item.hold_reason || '').replaceAll('_',' ');
            return `<article>
              <span>${esc(String(item.execution_mode || 'manual'))} · ${Number(item.score_percent || 0)}/100</span>
              <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
              <p>${esc(String(item.execution_state || 'unknown').replaceAll('_',' '))} · ${esc(String(item.coordination_action || 'observe').replaceAll('_',' '))}</p>
              <small>${esc(item.executor || 'cloud')}${hold ? ` · held: ${esc(hold)}` : ''}${deps ? ` · blocked by ${deps} goal${deps === 1 ? '' : 's'}` : ''}${shared ? ` · shared across ${shared + 1} goals` : ''}</small>
            </article>`;
          }).join('')}
        </div>
      </section>` : ''}

      ${autonomyItems.length ? `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Autonomous Projects</strong><span>v24.70 continues explicitly autonomous goals through existing milestones, objectives, approvals and workers.</span></div>
        </div>
        <div class="chat-brain-metrics">
          ${brainMetric('Autonomous', Number(autonomy.counts?.autonomous || 0))}
          ${brainMetric('Supervised', Number(autonomy.counts?.supervised || 0))}
          ${brainMetric('Needs you', Number(autonomy.counts?.requires_user || 0))}
        </div>
        <div class="chat-brain-memory-list">
          ${autonomyItems.map(item => {
            const rec = item.recommendation || {};
            return `<article>
              <span>${esc(String(item.execution_mode || 'manual'))}</span>
              <strong>${esc(item.title || ('Goal #' + Number(item.goal_id || 0)))}</strong>
              <p>${esc(String(item.execution_state || 'unknown').replaceAll('_',' '))} · ${Number(item.progress_percent || 0)}% verified</p>
              <small>${esc(String(rec.action || 'observe').replaceAll('_',' '))}${rec.requires_user ? ' · needs you' : ''}</small>
            </article>`;
          }).join('')}
        </div>
      </section>` : ''}

      <section class="chat-activity-section chat-brain-priorities-section">
        <div class="chat-activity-section-head">
          <div><strong>Current Priorities</strong><span>${namespace === 'system' ? 'Ranked by Agent Brain. Record the real outcome so future priorities learn from what happened.' : 'Named-Agent priorities appear only when the priority engine provides that Agent namespace.'}</span></div>
        </div>
        <div class="chat-brain-priority-list">
          ${priorities.length ? priorities.map(brainPriorityCard).join('') : '<div class="chat-activity-empty">No fresh high-value priorities for this Agent scope right now.</div>'}
        </div>
      </section>

      <section class="chat-activity-section">
        <div class="chat-activity-section-head">
          <div><strong>Operational Activity</strong><span>${namespace === 'system' ? 'Tools, edits, transcriptions, knowledge saves and Agent opportunities' : 'Account-wide operations stay with the System Agent to avoid crossing Agent scopes.'}</span></div>
        </div>
        <div class="chat-notification-list chat-brain-operation-list">
          ${operations.length ? operations.map(item => `
            <article class="chat-notification-item chat-brain-operation">
              <span class="chat-notification-dot" aria-hidden="true"></span>
              <div>
                <strong>${esc(item.title || 'Agent activity')}</strong>
                ${item.body ? `<p>${esc(item.body)}</p>` : ''}
                <small>${esc(brainSourceLabel(item.source_type))} · ${esc(relative(item.created_at))}</small>
              </div>
              ${item.target_url ? `<a href="${esc(item.target_url)}">Open</a>` : ''}
            </article>`).join('') : '<div class="chat-activity-empty">No operational activity for this Agent scope.</div>'}
        </div>
      </section>

      ${eyesHistoryView()}
      <section class="chat-activity-section">
        <div class="chat-activity-section-head"><div><strong>Agent State Timeline</strong><span>Live-state history shown only where its scope is authoritative</span></div></div>
        <div class="chat-brain-timeline">
          ${events.length ? events.slice(0,30).map(event => `
            <article class="chat-brain-event">
              <span class="chat-brain-event-state ${esc(event.activity_state || 'idle')}"></span>
              <div><strong>${esc(event.task_title || stateLabel(event.activity_state))}</strong><p>${esc(stateLabel(event.previous_state))} → ${esc(stateLabel(event.activity_state))}${event.reason ? ` · ${esc(String(event.reason).replaceAll('_',' '))}` : ''}</p><small>${esc(event.surface || 'chat')} · ${esc(relative(event.created_at))}</small></div>
            </article>`).join('') : '<div class="chat-activity-empty">No scoped Agent state history yet.</div>'}
        </div>
      </section>

      <section class="chat-activity-section">
        <div class="chat-activity-section-head"><div><strong>Recent Memory</strong><span>Durable memories retained by this Agent Brain scope</span></div></div>
        <div class="chat-brain-memory-list">
          ${recent.length ? recent.map(memory => `<article><span>${esc(memory.memory_type || 'memory')}</span><strong>${esc(memory.subject || 'Memory')}</strong><p>${esc(memory.memory_text || '')}</p><small>${Number(memory.occurrence_count || 1)} occurrence${Number(memory.occurrence_count || 1) === 1 ? '' : 's'} · ${esc(relative(memory.last_seen_at))}</small></article>`).join('') : '<div class="chat-activity-empty">No durable memory in this Agent scope yet.</div>'}
        </div>
        ${themes.length ? `<div class="chat-brain-themes"><strong>Recurring themes</strong><div>${themes.slice(0,10).map(theme => `<span>${esc(theme.subject || '')}<small>${Number(theme.occurrence_count || 0)}</small></span>`).join('')}</div></div>` : ''}
      </section>`;
  }

  function eyesHistoryView() {
    const events=Array.isArray(state?.brain?.eyes_events)?state.brain.eyes_events:[];
    return `<section class="chat-activity-section" data-eyes-timeline>
      <div class="chat-activity-section-head"><div><strong>Agent Eyes Timeline</strong><span>Timestamped presence observations · identity matches are provisional</span></div></div>
      <div class="chat-brain-timeline">${events.length?events.slice(0,30).map(event=>{
        const at=event.received_at||event.occurred_at||'';
        return `<article class="chat-brain-event chat-eyes-event"><span class="chat-brain-event-state" aria-hidden="true"></span><div><strong>${esc(String(event.event_type||'').replace('agent_eyes.','').replaceAll('_',' '))}</strong><p>${esc(event.payload?.summary||'Participant activity')}</p><div class="chat-eyes-event-meta"><time datetime="${esc(at)}" title="${esc(at)}">${esc(relative(at))}</time><span>Agent Eyes · no account authority</span></div></div></article>`;
      }).join(''):'<div class="chat-activity-empty">No Agent Eyes activity yet. Saved observations will appear here when available.</div>'}</div>
    </section>`;
  }

  const youtubeHistoryOpen = () => activeTab === 'history'
    && document.body.classList.contains('chat-notification-drawer-open')
    && !window.VP3ParticipantContinuity?.selectedContext?.();

  function clearYoutubeHistory() {
    if (state) state.youtube_history = null;
  }

  function selectActivityTab(tab) {
    if (activeTab !== tab) clearHistoryRead();
    activeTab = tab;
    clearYoutubeHistory();
    render();
    if (youtubeHistoryOpen()) {
      queueHistoryRefresh();
      void refresh();
    }
  }

  function clearHistoryRead() {
    historyGeneration++;
    historyRows = null;
    historyReadError = false;
    historyRefreshPending = false;
    if (historyRefreshTimer) window.clearTimeout(historyRefreshTimer);
    historyRefreshTimer = 0;
  }

  function queueHistoryRefresh() {
    if (!youtubeHistoryOpen() || document.hidden || activityScopeError) return;
    historyRefreshPending = true;
    if (historyRefreshTimer || historyReading) return;
    historyRefreshTimer = window.setTimeout(async () => {
      historyRefreshTimer = 0;
      if (!youtubeHistoryOpen() || document.hidden || activityScopeError) return;
      historyRefreshPending = false;
      historyReading = true;
      const generation = historyGeneration;
      try {
        const data = await request('history');
        if (!Array.isArray(data.history)) throw new Error('History could not be verified.');
        if (generation !== historyGeneration || !youtubeHistoryOpen() || activityScopeError) return;
        historyRows = data.history;
        historyReadError = false;
        render();
      } catch (error) {
        if (generation !== historyGeneration || !youtubeHistoryOpen()) return;
        if ([401,403,419].includes(error?.status)) {
          historyRows = null;
          state = null;
          activityScopeError = true;
          activityReadError = 'Your Chat session changed. Reload Chat to see current activity.';
        } else historyReadError = true;
        render();
      } finally {
        historyReading = false;
        if (historyRefreshPending) queueHistoryRefresh();
      }
    },250);
  }

  function youtubeHistoryView() {
    const history = youtubeHistoryOpen() ? state?.youtube_history : null;
    if (!history) return '';
    const current = row => Number(row?.expires_at) > Date.now() / 1000;
    const plays = Array.isArray(history.plays) ? history.plays.filter(current) : [];
    const searches = Array.isArray(history.searches) ? history.searches.filter(current) : [];
    const chatLink = row => {
      const source = activitySourceUrl(row.chat_url);
      return source ? `<a href="${esc(source)}">Open Chat</a>` : '';
    };
    const connections = activitySourceUrl(history.connections_url);
    return `
      <section class="chat-activity-section" data-youtube-play-history aria-label="Played in VP3">
        <div class="chat-activity-section-head"><div><strong>Played in VP3</strong><span>Confirmed starts in the YouTube player for this Agent</span></div></div>
        <div class="chat-youtube-history">
          ${plays.length ? plays.map(row => {
            const date = new Date(Number(row.played_at) * 1000);
            const at = Number.isNaN(date.getTime()) ? '' : date.toISOString();
            return `<article><strong>${esc(row.title || 'YouTube video')}</strong><p>${esc(row.channel)}</p><footer><time datetime="${esc(at)}">${esc(relative(at))}</time>${chatLink(row)}</footer></article>`;
          }).join('') : `<p>${!history.playback_ready ? 'Playback history needs a VP3 database upgrade.'
            : history.capture_enabled ? 'No recent YouTube playback for this Agent.'
            : 'Turn on Played in VP3 in Connections to start saving playback.'}
            ${history.playback_ready && !history.capture_enabled && connections ? `<a href="${esc(connections)}">Open Connections</a>` : ''}</p>`}
        </div>
      </section>
      <section class="chat-activity-section" data-youtube-search-history aria-label="YouTube search results">
        <div class="chat-activity-section-head"><div><strong>YouTube search results</strong><span>Recent results returned to Chat for this Agent</span></div></div>
        <div class="chat-youtube-history">
          ${searches.length ? searches.map(row => {
            const videos = Array.isArray(row.videos) ? row.videos : [];
            const key = 'youtube-search:' + Number(row.message_id);
            return `<details data-activity-details="${esc(key)}"${activityDetails.has(key) ? ' open' : ''}>
              <summary>${esc(row.query || 'YouTube search')} · ${videos.length} result${videos.length === 1 ? '' : 's'}</summary>
              <ul>${videos.map(video => `<li>${esc(video.title)}${video.channel ? ' · ' + esc(video.channel) : ''}</li>`).join('')}</ul>
              <footer><time datetime="${esc(row.searched_at)}">${esc(relative(row.searched_at))}</time>${chatLink(row)}</footer>
            </details>`;
          }).join('') : '<p>No recent YouTube search results for this Agent.</p>'}
        </div>
      </section>`;
  }

  function historyView() {
    if (window.VP3ParticipantContinuity?.selectedContext?.()) return '<div class="chat-activity-empty">Return to your own Chat to view Agent History.</div>';
    const rows = historyRows || (Array.isArray(state?.history) ? state.history : []);
    let lastDay = '';
    return youtubeHistoryView() + `
      <section class="chat-activity-section">
        <div class="chat-activity-section-head"><div><strong>Agent History</strong><span>Saved conversations and proactive updates for the selected Agent</span></div></div>
        ${historyReadError ? '<div class="chat-activity-inline-error" role="status">Agent History could not refresh. <button type="button" data-history-retry>Retry</button></div>' : ''}
        <div class="chat-brain-history">
          ${rows.length ? rows.map(row => {
            const date = new Date(String(row.created_at || '').replace(' ', 'T'));
            const day = Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'});
            const divider = day && day !== lastDay ? `<div class="chat-brain-history-day">${esc(day)}</div>` : '';
            lastDay = day || lastDay;
            const link = row.turn_type === 'proactive_update' ? activitySourceUrl(row.source_url) : '';
            return `${divider}<article class="${esc(row.role || 'user')}"><div><strong>${row.role === 'assistant' ? 'Agent' : 'You'}</strong><span>${esc(row.input_mode || 'text')}</span><small>${esc(relative(row.created_at))}</small></div><p>${esc(row.message || '')}</p><footer>${link ? `<a href="${esc(link)}">Open in Chat</a>` : `Conversation ${Number(row.conversation_id || 0)}${row.turn_type ? ` · ${esc(String(row.turn_type).replaceAll('_',' '))}` : ''}`}</footer></article>`;
          }).join('') : '<div class="chat-activity-empty">No conversation history in this Agent scope yet.</div>'}
        </div>
      </section>`;
  }

  function render() {
    if (!drawer) return;
    drawer.querySelectorAll('[data-notification-tab]').forEach(tab => {const active=tab.dataset.notificationTab===activeTab;tab.classList.toggle('active',active);tab.setAttribute('aria-selected',String(active));tab.tabIndex=active?0:-1;});
    const count = drawer.querySelector('[data-notification-tab-count]');
    const unread = Number(state?.notifications?.unread || 0) + missionUnread;
    if (count) {
      count.hidden = unread < 1;
      count.textContent = unread > 99 ? '99+' : String(unread);
    }
    const body = drawer.querySelector('[data-notification-drawer-body]');
    if (!body) return;
    const showTopOfMind = activeTab === 'brain' && !activityScopeError;
    const updateBody = markup => {
      const workView = showTopOfMind ? body.querySelector(':scope > [data-agent-top-of-mind]') : null;
      if (workView) {
        for (const child of Array.from(body.childNodes)) if (child !== workView) child.remove();
        workView.insertAdjacentHTML('afterend', markup);
      } else {
        const topOfMind = showTopOfMind ? '<section class="agent-top-of-mind" data-agent-top-of-mind aria-label="Top of Mind"></section>' : '';
        body.innerHTML = topOfMind + markup;
      }
    };
    const publishWorkView = () => window.dispatchEvent(new CustomEvent('vp3:activity-center-view',{detail:{
      tab:activeTab,open:!drawer.hidden && document.body.classList.contains('chat-notification-drawer-open'),
      topOfMindHost:body.querySelector('[data-agent-top-of-mind]')
    }}));
    body.setAttribute('aria-labelledby','chatActivityTab-'+activeTab);
    if (!state && (activeTab !== 'history' || historyRows === null)) {
      updateBody(activityReadError ? `<div class="chat-activity-inline-error" role="status">${esc(activityReadError)} <button type="button" data-notification-retry>Retry</button></div>${!activityScopeError && activeTab === 'notifications' ? profileAttention?.view() || '' : ''}` : '<div class="chat-activity-loading">Loading Activity Center…</div>');
      publishWorkView();
      return;
    }
    updateBody(activeTab === 'brain' ? brainView() : activeTab === 'history' ? historyView() : activeTab === 'eyes' ? eyesHistoryView() : notificationView());
    if (state?.reader_issues&&!activityReadError){
      const issues=Object.entries(state.reader_issues).slice(0,8).map(([name,code])=>
        esc(name.replace(/([A-Z])/g,' $1').replaceAll('_',' '))+' ('+(code==='storage_error'?'storage unavailable':'read failed')+')');
      body.insertAdjacentHTML('afterbegin','<div class="chat-activity-inline-error" role="status">Could not load '+issues.join(', ')+'. <button type="button" data-notification-retry>Retry</button></div>');
    }
    if (activityReadError) body.insertAdjacentHTML('afterbegin', `<div class="chat-activity-inline-error" role="status">${esc(activityReadError)} <button type="button" data-notification-retry>Retry</button></div>`);
    if(activeTab==='brain'){window.VP3ChatDiagnostics?.renderBrain(body);window.VP3ProjectKnowledgeR6?.renderBrain(body);window.VP3ProjectKnowledgeR7?.renderBrain(body);window.VP3KnowledgeActionsR8?.renderBrain(body);}
    // Research owns Mission inventory. Opening Top of Mind does not mount the
    // global worker backlog or start the Mission/schedule pollers.
    if (activeTab === 'notifications' && typeof window.VP3_AGENT_MISSION_NOTIFICATIONS === 'function') {
      const missions=body.querySelector('[data-mission-notices]');if(missions)window.VP3_AGENT_MISSION_NOTIFICATIONS(missions);
    }
    updateUnread();
    publishWorkView();
  }

  async function refresh(showError = false) {
    if (busy || mainFeedOutcomeBusy || attentionRun || pendingStateWrites) return;
    try {
      if (!await requestState('state', null, youtubeHistoryOpen() ? {youtube_history:1} : {})) return;
      if (!youtubeHistoryOpen()) clearYoutubeHistory();
      activityReadError = '';
      activityScopeError = false;
      if (Object.prototype.hasOwnProperty.call(state, 'agent_voice_enabled')) {
        agentVoicePreference = state.agent_voice_enabled !== false;
      }
      render();
      syncMainFeedBrainOutcomeControls();
    } catch (error) {
      activityReadError = error?.timeout?'Activity Center timed out after 30 seconds. Retry to check current activity.':
        'Activity Center could not refresh. Retry to check current activity.';
      try{validateActivityScope();}catch{return;}
      if (state) state = {...state,youtube_history:null};
      if ([401,403,409,419].includes(error?.status)) {
        state = null;checkedSources.clear();lastActivityRead=0;
        clearHistoryRead();
        activityScopeError = true;
        activityReadError = 'Your Chat session changed. Reload Chat to see current activity.';
        cancelSpeech();
      }
      render();
    }
  }

  function openDrawer() {
    ensureDrawer();
    const transition = ++drawerTransition;
    if (!document.body.classList.contains('chat-notification-drawer-open')) {
      drawer.querySelector('[data-agent-top-of-mind]')?.remove();
    }
    drawer.hidden = false;
    if (cfg.mainPush) window.VP3MainPushOpenV1?.(drawer);
    backdrop.hidden = false;
    requestAnimationFrame(() => {
      if (transition !== drawerTransition) return;
      drawer.classList.add('open');
      backdrop.classList.add('open');
    });
    button?.setAttribute('aria-expanded', 'true');
    document.body.classList.add('chat-notification-drawer-open');
    render();
    queueHistoryRefresh();
    void refresh(true);
    void profileAttention?.refresh({present:false});
  }

  function closeDrawer() {
    if (!drawer) return;
    const transition = ++drawerTransition;
    clearYoutubeHistory();
    clearHistoryRead();
    drawer.classList.remove('open');
    backdrop.classList.remove('open');
    button?.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('chat-notification-drawer-open');
    window.dispatchEvent(new CustomEvent('vp3:activity-center-view',{detail:{tab:activeTab,open:false,topOfMindHost:null}}));
    window.setTimeout(() => {
      if (transition === drawerTransition && !drawer?.classList.contains('open')) {
        drawer.hidden = true;
        backdrop.hidden = true;
      }
    }, 180);
  }

  async function mutate(action, payload = {}) {
    if (busy) return;
    busy = true;
    try {
      if (!await requestState(action, payload)) return;
      render();
      syncMainFeedBrainOutcomeControls();
    } catch (error) {
      if ([401,403,419].includes(error?.status)) {
        state = null;
        clearHistoryRead();
        activityScopeError = true;
        activityReadError = 'Your Chat session changed. Reload Chat to see current activity.';
        cancelSpeech();
        render();
        return;
      }
      const body = drawer?.querySelector('[data-notification-drawer-body]');
      const fallback = action === 'brain_outcome' ? 'Could not record Brain outcome.' : 'Could not update notification.';
      if (body) body.insertAdjacentHTML('afterbegin', `<div class="chat-activity-inline-error">${esc(error instanceof Error ? error.message : fallback)}</div>`);
    } finally {
      busy = false;
    }
  }

  function handleDrawerClick(event) {
    if (profileAttention?.handleClick(event)) return;
    if (event.target.closest('[data-history-retry]')) { queueHistoryRefresh(); return; }
    if (event.target.closest('[data-notification-retry]')) { void refresh(true); void profileAttention?.refresh({present:false}); return; }
    const tab = event.target.closest('[data-notification-tab]');
    if (tab) {
      selectActivityTab(tab.dataset.notificationTab || 'notifications');
      return;
    }
    const outcomeButton = event.target.closest('[data-brain-outcome]');
    if (outcomeButton) {
      const hash = String(outcomeButton.dataset.brainOutcomeHash || '');
      const outcome = String(outcomeButton.dataset.brainOutcome || '');
      if (/^[a-f0-9]{40}$/.test(hash) && ['successful','resolved','unsuccessful','ignored'].includes(outcome)) {
        void mutate('brain_outcome', {hash, outcome});
      }
      return;
    }
    if (event.target.closest('[data-notification-mark-all]')) {
      void mutate('mark_all_read');
      return;
    }
    const item = event.target.closest('[data-notification-id]');
    if (!item) return;
    const id = Number(item.dataset.notificationId || 0);
    if (id < 1) return;
    const saved = state?.notifications?.items?.find(row => Number(row.id) === id);
    if (saved?.source_type === 'profile_event') return;
    if (event.target.closest('[data-notification-open]')) {
      if (item.classList.contains('unread')) void request('mark_read', {notification_id:id}).catch(() => {});
      return;
    }
    if (event.target.closest('[data-notification-read]') || item.classList.contains('unread')) void mutate('mark_read', {notification_id:id});
  }

  function keepBellNextToProfile() {
    const menu = document.getElementById('chatNotificationMenu');
    const profile = document.getElementById('chatProfileMenu');
    const actions = document.querySelector('.chat-topbar-actions');
    if (!menu || !profile || !actions) return;
    if (menu.nextElementSibling !== profile) actions.insertBefore(menu, profile);
  }

  function continuity() {
    return window.STONEFELLOW_CHAT_CONTINUITY_V87 || {};
  }

  function chatCanvasAvailable() {
    return typeof continuity().openConversation === 'function';
  }

  function activeConversationId() {
    return Math.max(0, Number(continuity().conversationId?.() || 0));
  }

  function activeAgentId() {
    return Math.max(0, Number(continuity().agentId?.() || 0));
  }

  async function showAttentionConversation(conversationId, messageId, isCurrent = () => true) {
    const id = Math.max(0, Number(conversationId || 0));
    const chat = continuity();
    const agent = activeAgentId(), stored = Number(messageId);
    if (!isCurrent() || id < 1 || id !== activeConversationId() || !Number.isSafeInteger(stored) || stored < 1 || typeof chat.syncConversation !== 'function' || String(document.getElementById('chatInput')?.value || '').trim()) return false;
    await chat.syncConversation(id);
    if (!isCurrent() || id !== activeConversationId() || agent !== activeAgentId() || String(document.getElementById('chatInput')?.value || '').trim()) return false;
    return Boolean(document.querySelector(`#chatThread [data-chat-message-id="${stored}"][data-chat-conversation-id="${id}"]`));
  }

  function voiceButton() {
    return document.getElementById('chatVoiceButton');
  }

  function voiceIsOn() {
    return Boolean(window.STONEFELLOW_CHAT_CONTINUITY?.isVoice?.() || continuity().isVoice?.());
  }

  function setVoiceMode(enabled) {
    const control = voiceButton();
    if (!control || control.disabled) return false;
    const current = voiceIsOn();
    if (current !== Boolean(enabled)) control.click();
    return voiceIsOn();
  }

  function agentVoiceEnabled() {
    return agentVoicePreference !== false;
  }

  function waitForAgentIdle(canSpeak,readyToSpeak,timeoutMs = 30000) {
    const deadline = Date.now() + timeoutMs;
    return new Promise(resolve => {
      const tick = () => {
        const mode = String(document.body.dataset.stonefellowAgentState || 'idle');
        if (!canSpeak()) { resolve(false); return; }
        if (readyToSpeak() && !continuity().isBusy?.() && !window.STONEFELLOW_CHAT_CONTINUITY?.pendingVoiceSubmit?.() && !window.STONEFELLOW_CHAT_CONTINUITY?.isBusy?.() && !window.VP3ConversationControls?.isReplyCapturePending?.() && !['processing','speaking'].includes(mode)) {
          resolve(true);
          return;
        }
        if (Date.now() >= deadline) { resolve(false); return; }
        window.setTimeout(tick, 120);
      };
      tick();
    });
  }

  function announceSpeechState(state, text = '', completed=false, autoReply=true) {
    try {
      window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{
        detail:{state:String(state||''),text:String(text||''),completed:completed===true,autoReply}
      }));
    } catch (_error) {}
  }

  function cancelSpeech() {
    speechGeneration += 1;
    const cancel = activeSpeechCancel;
    activeSpeechCancel = null;
    try { cancel?.(); } catch (_error) {}
    return true;
  }

  function playAnnouncement(message, generation, canSpeak, {start, stop, onStarted, onComplete, onPlaybackStart, onPlaybackIssue, signal, autoReply, timeout=0}) {
    return new Promise(resolve => {
      let started = false;
      let closed = false;
      let watchdog = 0;
      const close = (completed=false) => {
        if (closed) return;
        closed = true;
        clearTimeout(watchdog);
        signal?.removeEventListener('abort',cancel);
        if (activeSpeechCancel === cancel) activeSpeechCancel = null;
        if (!started) { resolve(false); return; }
        announceSpeechState('end',message,completed,autoReply);
        Promise.resolve().then(() => onComplete?.(completed)).catch(() => {}).finally(() => resolve(true));
      };
      const cancel = () => {
        close();
        try { stop(); } catch (_error) {}
      };
      activeSpeechCancel = cancel;
      const onStart = () => {
        if (closed || started) return;
        if (!canSpeak() || generation !== speechGeneration) { cancel(); return; }
        started = true;
        announceSpeechState('start',message,false,autoReply);
        onStarted(true);
        try { onPlaybackStart?.(); } catch (_error) {}
      };
      signal?.addEventListener('abort',cancel,{once:true});
      if (signal?.aborted) { cancel(); return; }
      if (timeout) watchdog = setTimeout(() => {
        try { onPlaybackIssue?.('playback_timeout'); } catch (_error) {}
        cancel();
      },timeout);
      try {
        Promise.resolve(start({onStart,onEnd:() => close(true),onError:() => close()})).then(result => {
          if (result === true) onStart();
          if (result === false && !started) close();
        }).catch(() => close());
      } catch (_error) { close(); }
    });
  }

  function browserSpeak(message,generation,canSpeak,options) {
    if (!window.speechSynthesis || !window.SpeechSynthesisUtterance) return false;
    return playAnnouncement(message,generation,canSpeak,{
      ...options,timeout:Math.min(180000,Math.max(15000,message.length*100+5000)),
      stop:() => window.speechSynthesis.cancel(),
      start:({onStart,onEnd,onError}) => {
        const utterance = new window.SpeechSynthesisUtterance(message);
        if (options.voice) utterance.voice = options.voice;
        utterance.onstart = onStart;
        utterance.onend = onEnd;
        utterance.onerror = event => {
          const issue = event?.error;
          const code = issue === 'not-allowed' ? 'playback_autoplay' :
            ['audio-hardware','audio-busy','audio-unavailable'].includes(issue) ? 'playback_device' :
            ['voice-unavailable','language-unavailable'].includes(issue) ? 'playback_voice' :
            ['canceled','interrupted'].includes(issue) ? 'playback_cancelled' : 'playback_failed';
          try { options.onPlaybackIssue?.(code); } catch (_error) {}
          onError();
        };
        window.speechSynthesis.cancel();
        window.speechSynthesis.speak(utterance);
      }
    });
  }

  async function speakWithExistingVoice(text, generation, canSpeak=()=>true, options={onStarted:()=>{}}) {
    if (!agentVoiceEnabled() || generation !== speechGeneration) return false;
    if (!canSpeak()) return false;
    const message = String(text || '').trim();
    if (!message) return false;
    const readyToSpeak = options.readyToSpeak || (() => true);
    if (!await waitForAgentIdle(canSpeak,readyToSpeak)) return false;
    if (!canSpeak() || generation !== speechGeneration) return false;

    const allowed=canSpeak;canSpeak=()=>allowed()&&readyToSpeak()&&!continuity().isBusy?.();
    if (!canSpeak()) return false;
    let spoken = false;
    const PremiumVoice = window.StonefellowPremiumVoiceV122;
    if (!options.browserOnly && !options.voice && typeof PremiumVoice === 'function') {
      try {
        const premium = options.premium || PremiumVoice({
          agentEndpoint:(()=>{const u=new URL(String(window.STONEFELLOW_CHAT?.endpoint || cfg.agentEndpoint || '/api/chat-v236.php'),location.href);const id=activeAgentId();if(id>0)u.searchParams.set('agent',String(id));return u.href;})(),
          csrf:String(cfg.csrf || '')
        });
        spoken = await playAnnouncement(message,generation,canSpeak,{
          ...options,start:callbacks => premium.speak(message,callbacks),stop:() => premium.stop?.()
        });
      } catch (_error) {
        spoken = false;
      }
    }
    if (!spoken && canSpeak() && generation === speechGeneration) spoken = await browserSpeak(message,generation,canSpeak,options);
    return spoken === true;
  }

  function queueSpeech(text,canSpeak=()=>true,options={}) {
    const generation = speechGeneration;
    const allowed = () => !options.signal?.aborted && agentVoiceEnabled() && canSpeak();
    let onStarted;
    const started = new Promise(resolve => { onStarted=resolve; });
    speechQueue = speechQueue
      .then(() => generation === speechGeneration && allowed() ? speakWithExistingVoice(text,generation,allowed,{...options,onStarted}) : false)
      .then(onStarted,() => onStarted(false));
    return started;
  }

  function attentionIsCurrent(generation = attentionGeneration) {
    return generation === attentionGeneration && !attentionPageHidden;
  }

  function stopAttentionPolling() {
    attentionGeneration += 1;
    if (attentionTimer) window.clearInterval(attentionTimer);
    attentionTimer = 0;
    const previous = attentionRun;
    attentionRun = null;
    previous?.controller.abort();
  }

  function createProfileAttention() {
    return window.VP3ProfileAttentionPa4b?.create({mode:'chat',onChange:()=>{if(activeTab==='notifications')render();},onMutation:()=>void refresh(),onOpen:conversationId=>window.STONEFELLOW_PROFILE_ACTIVITY?.open?.({tab:'conversations',conversationId})}) || null;
  }

  function hideAttentionPage() {
    attentionPageHidden = true;
    stopAttentionPolling();
    profileAttention?.dispose();
    profileAttention = null;
  }

  function restoreAttentionPage() {
    if (!attentionPageHidden) return;
    attentionPageHidden = false;
    profileAttention = createProfileAttention();
    if (!window.VP3_COGNITIVE_PRESENTATION_V510?.ownsBrainPresentation) observeMainFeedBrainPriorities();
    startAttentionPolling();
  }

  async function presentAttention(item, speak = true, generation = attentionGeneration) {
    if (!attentionIsCurrent(generation)) return false;
    const notificationId = Number(item?.id || 0);
    if (notificationId < 1) return true;
    if (item?.source_type === 'profile_event') { await profileAttention?.refresh(); return attentionIsCurrent(generation); }
    const connectionNotice = item?.source_type === 'agent_connection_activation';
    if (connectionNotice) {
      if (!attentionIsCurrent(generation) || !canPresentConnectionNotice()) return false;
      if (activeConversationId() < 1) await continuity().ensureConversation?.();
      if (!attentionIsCurrent(generation) || !canPresentConnectionNotice()) return false;
    }
    const capturedConversation = activeConversationId(), capturedAgent = activeAgentId();
    if (capturedConversation < 1 || String(document.getElementById('chatInput')?.value || '').trim()) return false;
    const data = await request('present_attention', {
      notification_id:notificationId,
      conversation_id:capturedConversation,
      agent_id:capturedAgent
    });
    if (!attentionIsCurrent(generation)) return false;
    if (capturedConversation !== activeConversationId() || capturedAgent !== activeAgentId() || String(document.getElementById('chatInput')?.value || '').trim()) throw new Error('Chat context changed before notification presentation.');
    if(data.presentation_owner==='profile_handoff_pa3'){
      window.dispatchEvent(new Event('vp3:profile-handoff-refresh'));
      return true;
    }
    if(data.presentation_owner==='profile_speech_pa4a'){window.VP3ProfileSpeechPa4a?.refresh?.();return true;}
    if(data.presentation_owner==='profile_attention_pa4b'){await profileAttention?.refresh();return attentionIsCurrent(generation);}
    if (!data.handled) return true;

    const surfaced = await showAttentionConversation(
      Number(data.conversation_id || 0),
      Number(data.message_id || 0),
      () => attentionIsCurrent(generation)
    );
    if (!attentionIsCurrent(generation)) return false;
    if (!surfaced) {
      throw new Error('Actionable notification could not be surfaced in Agent Chat.');
    }

    if (speak && !data.duplicate && data.voice_allowed !== false) {
      if (connectionNotice) {
        queueSpeech(String(data.speech || ''), () => attentionIsCurrent(generation) && connectionNoticeContextReady()
          && capturedConversation === activeConversationId() && capturedAgent === activeAgentId(),
        {readyToSpeak:canPresentConnectionNotice,autoReply:false});
      } else queueSpeech(String(data.message || ''), () => attentionIsCurrent(generation));
    }
    if (data.preserve_unread === true) return true;
    // Legacy non-Profile integrations (including Radar) retain their delivery
    // acknowledgement. Profile lifecycle reads use the explicit PA4B action.
    if (!await requestState('mark_read', {notification_id:notificationId})) return true;
    if (!attentionIsCurrent(generation)) return false;
    render();
    syncMainFeedBrainOutcomeControls();
    return true;
  }

  function connectionNoticeContextReady() {
    return !document.hidden && continuity().isReady?.() === true
      && document.getElementById('chatThread')?.dataset.view === 'chat'
      && !String(document.getElementById('chatInput')?.value || '').trim();
  }

  function canPresentConnectionNotice() {
    const mode = String(document.body?.dataset.stonefellowAgentState || '');
    return connectionNoticeContextReady() && !continuity().isBusy?.()
      && !['processing','speaking','recording','listening'].includes(mode);
  }

  async function pollAttention(bootstrap = false, scope = '', generation = attentionGeneration) {
    if (window.VP3PageLeavingV1?.() || !attentionIsCurrent(generation)) return;
    const orderScope = scope === 'profile_orders';
    const connectionScope = scope === 'connection_activations';
    if (scope === 'profile' && !document.hidden) await profileAttention?.refresh();
    if (window.VP3PageLeavingV1?.() || !attentionIsCurrent(generation)) return;
    if (window.VP3_COGNITIVE_PRESENTATION_V510?.ownsAttention && scope !== 'profile' && !orderScope && !connectionScope) return;
    if (!chatCanvasAvailable()) return;
    if (connectionScope && !canPresentConnectionNotice()) return;
    if (scope === 'profile' || orderScope) {
      const chat = continuity();
      if (chat.isRestoring?.() || chat.isReady?.() === false || String(document.getElementById?.('chatInput')?.value || '').trim()) return;
      if (['processing','speaking','recording'].includes(String(document.body?.dataset.stonefellowAgentState || ''))) return;
    }
    if (attentionRun || (document.hidden && !bootstrap)) return;
    const run = {controller:new AbortController()};
    attentionRun = run;
    let noticeActivity = false;
    try {
      const cursor = connectionScope ? connectionActivationCursor
        : orderScope ? profileOrderCursor : scope === 'profile' ? profileAttentionCursor : attentionCursor;
      if (scope === 'profile') bootstrap = cursor === 0;
      const data = await request('attention', null, {after_id:bootstrap ? 0 : cursor, ...(scope ? {scope} : {})}, run.controller.signal);
      if (!attentionIsCurrent(generation)) return;
      const items = Array.isArray(data.items) ? data.items : [];
      noticeActivity = (orderScope || connectionScope) && items.length > 0;
      for (let index = 0; index < items.length; index += 1) {
        const speak = !bootstrap || index === items.length - 1;
        if (!attentionIsCurrent(generation)) return;
        if (await presentAttention(items[index], speak, generation) === false) throw new Error('Notification presentation was deferred.');
        if (!attentionIsCurrent(generation)) return;
      }
      if (connectionScope) connectionActivationCursor = Math.max(connectionActivationCursor, Number(data.latest_id || 0));
      else if (orderScope) profileOrderCursor = Math.max(profileOrderCursor, Number(data.latest_id || 0));
      else if (scope === 'profile') profileAttentionCursor = Math.max(profileAttentionCursor, Number(data.latest_id || 0));
      else attentionCursor = Math.max(attentionCursor, Number(data.latest_id || 0));
    } catch (_error) {
      // Keep the cursor unchanged so a failed canvas presentation is retried
      // instead of silently consuming an actionable notification.
    } finally {
      if (attentionRun === run) attentionRun = null;
      if (noticeActivity && attentionIsCurrent(generation)) void refresh(false);
    }
  }

  function startAttentionPolling() {
    if (!attentionIsCurrent() || attentionTimer || !chatCanvasAvailable()) return;
    const generation = attentionGeneration;
    const cognitiveOwnsAttention = window.VP3_COGNITIVE_PRESENTATION_V510?.ownsAttention;
    void pollAttention(false, 'profile', generation).then(() => pollAttention(false, 'connection_activations', generation)).then(() => pollAttention(false, 'profile_orders', generation));
    if (!cognitiveOwnsAttention) void pollAttention(true, '', generation);
    attentionTimer = window.setInterval(async () => {
      await pollAttention(false, 'connection_activations', generation);
      await pollAttention(false, 'profile_orders', generation);
      if (!cognitiveOwnsAttention) {
        await pollAttention(false, '', generation);
        await pollAttention(false, 'profile', generation);
      }
    }, 5000);
  }

  if(cfg.orbOnly){
    // The floating Agent opens the same Brain view without needing a header
    // bell. Opening it remains an explicit view action, never inference.
    window.STONEFELLOW_NOTIFICATION_CENTER={
      openBrain:()=>{activeTab='brain';openDrawer();render();},close:closeDrawer,
      announceWhen:(text,canSpeak,options)=>queueSpeech(String(text||''),canSpeak,options),cancelSpeech};
    window.addEventListener('stonefellow:agent-voice',event=>{agentVoicePreference=event.detail?.enabled!==false;if(!agentVoicePreference)cancelSpeech();});
    window.addEventListener('pagehide',cancelSpeech,{once:true});
    return;
  }

  window.addEventListener('vp3:mission-notifications',event=>{
    missionUnread=Math.max(0,Number(event.detail?.unread)||0);updateUnread();
    // Preserve the open details node: replacing it emits another toggle and
    // can restart the Mission fetch while the user is clicking its controls.
    if(drawer?.classList.contains('open')&&activeTab==='notifications'){
      const host=drawer.querySelector('[data-mission-notices]');if(host)window.VP3_AGENT_MISSION_NOTIFICATIONS?.(host);
    }
  });
  if (!ownNotificationButton()) return;
  window.VP3_ACTIVITY_CENTER_INITIALIZED=true;
  ensureDrawer();
  profileAttention = createProfileAttention();
  keepBellNextToProfile();
  if (!window.VP3_COGNITIVE_PRESENTATION_V510?.ownsBrainPresentation) observeMainFeedBrainPriorities();
  const actions = document.querySelector('.chat-topbar-actions');
  if (actions) new MutationObserver(keepBellNextToProfile).observe(actions, {childList:true});
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && drawer?.classList.contains('open')) closeDrawer();
  });
  window.addEventListener('stonefellow:agent-voice', event => {
    agentVoicePreference = event.detail?.enabled !== false;
    if (!agentVoicePreference) cancelSpeech();
  });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) queueHistoryRefresh();
    if (!document.hidden && chatCanvasAvailable()) {
      const generation = attentionGeneration;
      void pollAttention(false,'connection_activations',generation).then(() => pollAttention(false,'',generation)).then(() => pollAttention(false,'profile',generation));
    }
  });
  window.addEventListener('vp3:chat-context-ready',()=>{
    const generation = attentionGeneration;
    if(!document.hidden)void pollAttention(false,'connection_activations',generation).then(() => pollAttention(false,'profile',generation));
  });
  window.addEventListener('vp3:participant-selection-changed', () => {
    clearYoutubeHistory();
    clearHistoryRead();
    if (activeTab === 'history') render();
    if (youtubeHistoryOpen()) {
      queueHistoryRefresh();
      void refresh();
    }
  });
  window.addEventListener('vp3:youtube-history-changed', () => {
    if (youtubeHistoryOpen()) void refresh();
  });
  window.addEventListener('vp3:chat-message-persisted', queueHistoryRefresh);
  window.addEventListener('vp3:chat-history-updated', queueHistoryRefresh);
  window.addEventListener('pagehide', () => {
    hideAttentionPage();
    if (mainFeedRefreshTimer) window.clearTimeout(mainFeedRefreshTimer);
    mainFeedRefreshTimer = 0;
    mainFeedObserver?.disconnect();
    mainFeedObserver = null;
    clearHistoryRead();
    cancelSpeech();
  });
  window.addEventListener('pageshow', restoreAttentionPage);

  window.STONEFELLOW_NOTIFICATION_CENTER = {
    open:openDrawer,
    openBrain:() => { activeTab='brain'; openDrawer(); render(); },
    openHistory:() => { activeTab='history'; openDrawer(); render(); },
    openEyes:() => { activeTab='eyes'; openDrawer(); render(); },
    close:closeDrawer,
    refresh,
    pollAttention,
    pollProfileAttention:() => pollAttention(false, 'profile'),
    announce:text => queueSpeech(String(text || '')),
    announceWhen:(text,canSpeak,options) => queueSpeech(String(text || ''),canSpeak,options),
    cancelSpeech,
    syncMainFeedOutcomes:syncMainFeedBrainOutcomeControls
  };
  void refresh(false).finally(startAttentionPolling);
})();
