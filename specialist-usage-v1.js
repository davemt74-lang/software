(() => {
  'use strict';
  if (window.VP3SpecialistUsage) return;
  const periods = new Map([['subscription','Current subscription period'],['today','Today'],['month','This calendar month'],['all','All recorded time']]);
  const counts = ['executions','provider_executions','model_tokens','cloud_tokens','known_cost_micros','unknown_cost_requests','unknown_usage_requests','pending_requests'];
  const integer = value => Number.isSafeInteger(value) && value >= 0;
  const number = value => value.toLocaleString();
  const quantity = (value,label,plural = label + 's') => `${number(value)} ${value === 1 ? label : plural}`;
  const node = (tag,text = '',className = '') => {
    const value = document.createElement(tag); value.textContent = text;
    if (className) value.className = className;
    return value;
  };
  const button = (text,action) => {const value = node('button',text); value.type = 'button'; value.addEventListener('click',action); return value;};
  const validSummary = value => value && counts.every(key => integer(value[key])) && value.currency === 'USD'
    && ['legacy_debit_entries','legacy_debit_model_tokens','legacy_debit_known_cost_micros','legacy_debit_unknown_cost_entries','unknown_split_requests',
      'receipt_outside_period_debit_entries','receipt_outside_period_cloud_tokens'].every(key => value[key] === undefined || integer(value[key]));
  const money = micros => new Intl.NumberFormat(undefined,{style:'currency',currency:'USD',minimumFractionDigits:2,maximumFractionDigits:6}).format(micros / 1000000);
  const costLabel = summary => summary.unknown_cost_requests > 0
    ? (summary.known_cost_micros > 0 ? money(summary.known_cost_micros) + ' + unknown' : 'Unavailable') : money(summary.known_cost_micros);
  const rowLabel = summary => {
    if (!validSummary(summary)) return '';
    const legacy = summary.legacy_debit_entries || 0;
    if (!summary.executions && !legacy && !summary.cloud_tokens) return 'No recorded usage in this period';
    return `${quantity(summary.executions,'execution')}${legacy ? ` · ${quantity(legacy,'historical debit')}` : ''} · ${number(summary.cloud_tokens)} VP3 tokens charged · Est. ${costLabel(summary)}`;
  };
  const dateLabel = value => {
    if (!value) return '';
    const date = new Date(/[zZ]|[+-]\d\d:\d\d$/.test(value) ? value : value.replace(' ','T') + 'Z');
    return Number.isFinite(date.valueOf()) ? new Intl.DateTimeFormat(undefined,{year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'UTC'}).format(date) : '';
  };
  function metrics(summary) {
    const list = node('dl','','su-summary');
    const values = [
      ['Recorded executions',number(summary.executions),(summary.legacy_debit_entries || 0) ? `${quantity(summary.legacy_debit_entries,'historical debit record')} listed separately` : 'Saved execution receipts'],
      ['Reported model tokens',number(summary.model_tokens),summary.unknown_usage_requests ? `${quantity(summary.unknown_usage_requests,'call')} with usage unreported` : 'Reported token subtotal'],
      ['VP3 tokens charged',number(summary.cloud_tokens),'Recorded package and token-credit debits'],
      ['Estimated provider cost · USD',costLabel(summary),summary.unknown_cost_requests ? `${quantity(summary.unknown_cost_requests,'record')} without a cost estimate` : 'Using recorded or configured model rates']
    ];
    for (const [label,value,note] of values) {
      const item = node('div','','su-metric'), description = node('dd',value);
      description.append(node('small',note)); item.append(node('dt',label),description); list.append(item);
    }
    return list;
  }
  function coverage(summary) {
    const notes = [];
    if (summary.pending_requests) notes.push(`${quantity(summary.pending_requests,'record')} ${summary.pending_requests === 1 ? 'is' : 'are'} pending; final usage may change.`);
    if (summary.unknown_split_requests) notes.push(`${quantity(summary.unknown_split_requests,'record')} without a complete input/output token split.`);
    if (summary.receipt_outside_period_debit_entries) notes.push(`${number(summary.receipt_outside_period_cloud_tokens || 0)} VP3 tokens settled in this period for executions recorded outside it. The recent execution list is not a complete debit ledger.`);
    return node('p',notes.join(' '),'su-note');
  }
  function accountBalance(balance) {
    const section = node('section','','su-balance'); section.dataset.usageBalance = '';
    section.append(node('h4','Current shared balance'),node('p','Account balance now, separate from the selected usage period.','su-note'));
    if (!balance || balance.status === 'unavailable' || balance.schema_ready === false) {
      section.append(node('p','The current shared balance is unavailable. Ask an administrator to check stored subscription and accounting records.','su-note')); return section;
    }
    if (balance.package?.name) section.append(node('p',balance.package.name,'su-note'));
    if (balance.unlimited === true) section.append(node('p','Unlimited allowance. Token credits and reservations are not separately reported for this account.','su-note'));
    else if (balance.status === 'no_subscription') section.append(node('p','No current subscription.','su-note'));
    else if (balance.status === 'renewal_due' || balance.period_refresh_due === true) section.append(node('p','Subscription renewal is pending. A new package allowance has not been applied.','su-note'));
    else if (balance.status === 'period_closed') section.append(node('p','The saved subscription period has ended. A renewed package allowance is not confirmed.','su-note'));
    const list = node('dl','','su-summary');
    for (const [label,key,capacity] of [['Package allowance','package_allowance',true],['Package tokens used','used',false],['Package remaining','package_remaining',true],
      ['Usable token credits','credits_remaining',false],['Reserved tokens','reserved',false],['Available after reservations','remaining',true]]) {
      const item = node('div','','su-metric');
      const text = capacity && balance.unlimited === true ? 'Unlimited' : integer(balance[key]) ? number(balance[key]) : 'Not reported';
      item.append(node('dt',label),node('dd',text)); list.append(item);
    }
    section.append(list);
    if (dateLabel(balance.period?.end)) section.append(node('p',`Saved subscription period ends ${dateLabel(balance.period.end)} UTC.`,'su-note'));
    else section.append(node('p','No subscription renewal boundary is available.','su-note'));
    if (dateLabel(balance.as_of)) section.append(node('p',`Balance recorded as of ${dateLabel(balance.as_of)} UTC.`,'su-note'));
    return section;
  }
  function recordList(report) {
    const list = node('ol','','su-records');
    const labels = new Map(report.by_specialist.map(item => [item.key,item.label]));
    const sources = {vp3_cloud:'System API',user_provider:'Personal API',homeserver_local:'HomeServer local',vp3_retrieval:'Retrieval',vp3_tool:'Tool'};
    const statuses = {pending:'Pending',completed:'Completed',failed:'Failed',rejected:'Rejected',unknown:'Usage unknown',legacy:'Historical record'};
    for (const item of report.recent) {
      const row = node('li','','su-record'), head = node('div','','su-record-head');
      const title = item.origin === 'subscription' ? 'Historical subscription debit' : (labels.get(item.specialist_id) || 'Unattributed');
      head.append(node('strong',title),node('span',statuses[item.service_status] || 'Recorded'));
      row.append(head,node('p',`${dateLabel(item.created_at)} UTC · ${sources[item.source] || 'Recorded source'}`));
      if (item.provider || item.model) row.append(node('p',[item.provider,item.model].filter(Boolean).join(' / ')));
      const cost = item.cost_status === 'known' && integer(item.cost_micros) ? money(item.cost_micros)
        : ({pending:'Pending',usage_unreported:'Usage unreported',unpriced:'Unpriced'}[item.cost_status] || 'Unavailable');
      const values = [['Reported model tokens',item.model_tokens === null ? 'Usage unreported' : number(item.model_tokens)],
        ['VP3 tokens charged',number(item.cloud_tokens)],['Estimated provider cost · USD',cost]];
      const details = node('dl');
      for (const [label,value] of values) {const pair = node('div'); pair.append(node('dt',label),node('dd',value)); details.append(pair);}
      row.append(details);
      if (item.cost_basis === 'current_configured_rates') row.append(node('p','Estimate uses current configured rates for this historical debit.'));
      list.append(row);
    }
    if (!report.recent.length) list.append(node('li','No matching usage records in this period.','su-note'));
    return list;
  }
  function validReport(report,period,specialist) {
    if (!report || report.period?.requested !== period || typeof report.period.available !== 'boolean'
      || report.period.timezone !== 'UTC' || typeof report.period.label !== 'string'
      || typeof report.period.as_of !== 'string' || !dateLabel(report.period.as_of)
      || ['start','end'].some(key => report.period[key] !== null && (typeof report.period[key] !== 'string' || !dateLabel(report.period[key])))) return false;
    if (report.available === false || !report.period.available) return true;
    return validSummary(report.summary) && Array.isArray(report.by_specialist) && report.by_specialist.length <= 100
      && new Set(report.by_specialist.map(row => row.key)).size === report.by_specialist.length
      && report.by_specialist.every(row => typeof row.key === 'string' && /^[a-z][a-z0-9-]{0,47}$/.test(row.key) && typeof row.label === 'string' && validSummary(row.summary))
      && Array.isArray(report.by_funding) && report.by_funding.length <= 10 && report.by_funding.every(row => typeof row.label === 'string' && validSummary(row.summary))
      && Array.isArray(report.recent) && report.recent.length <= 50 && report.recent.every(row => typeof row.created_at === 'string'
        && typeof row.specialist_id === 'string' && (specialist === 'all' || row.specialist_id === specialist)
        && (row.model_tokens === null || integer(row.model_tokens)) && integer(row.cloud_tokens)
        && (row.cost_micros === null || integer(row.cost_micros)) && ['known','unpriced','usage_unreported','pending'].includes(row.cost_status))
      && report.pagination && ['page','per_page','pages','total'].every(key => integer(report.pagination[key]))
      && report.pagination.page > 0 && report.pagination.pages > 0 && report.pagination.per_page > 0 && report.pagination.per_page <= 50;
  }
  function create(host,config) {
    if (!host || !config?.endpoint || !config.ownerBinding || !Number.isSafeInteger(config.subjectId) || config.subjectId < 1) return null;
    let endpoint; try {endpoint = new URL(config.endpoint,location.href);} catch (_) {return null;}
    if (endpoint.origin !== location.origin || endpoint.username || endpoint.password) return null;
    const admin = config.view === 'admin';
    let active = false, denied = false, sequence = 0, controller = null, report = null, period = 'subscription', filter = 'all', page = 1;
    let detailHost = null, detailBody = null, detailId = '', detailSequence = 0, detailController = null, detailPage = 1;
    host.classList.add('su-panel'); host.replaceChildren();
    const toolbar = node('div','','su-toolbar'), periodField = node('label','Usage period','su-field'), choice = node('select');
    choice.name = 'specialist_usage_period';
    for (const [value,label] of periods) {const option = node('option',label); option.value = value; choice.append(option);}
    periodField.append(choice); toolbar.append(periodField);
    const filterField = node('label','Specialist','su-field'), filterChoice = node('select'); filterChoice.name = 'specialist_usage_filter';
    const initialFilter = node('option','All specialists and unattributed'); initialFilter.value = 'all'; filterChoice.append(initialFilter);
    filterField.append(filterChoice); filterField.hidden = !admin; toolbar.append(filterField);
    const refreshButton = button('Refresh usage',() => void refresh()); toolbar.append(refreshButton);
    const subject = node('p','','su-subject'), dates = node('p','','su-period'), notice = node('p','','su-notice');
    notice.setAttribute('role','status'); notice.setAttribute('aria-live','polite');
    const retry = button('Retry loading usage',() => void refresh()); retry.hidden = true;
    const content = node(admin ? 'section' : 'details','','su-details');
    if (!admin) content.append(node('summary','All usage and attribution'));
    const body = node('div'); content.append(body);
    host.append(toolbar,subject,dates,notice,retry,content); subject.hidden = !admin; content.hidden = true;
    const context = () => active && !denied && (!config.isAllowed || config.isAllowed());
    const feedback = (text,error = false) => {notice.textContent = text; notice.classList.toggle('is-error',error);};
    const usable = () => report && report.available !== false && report.period.available;
    const summariesChanged = () => config.onSummary?.(context() && usable() ? report.by_specialist : null);
    function resetDetail() {
      detailSequence++; detailController?.abort(); detailController = null; detailPage = 1;
      if (detailBody) detailBody.replaceChildren(node('p',context() ? 'Open to load recorded usage.' : 'Usage is unavailable in this context.','su-note'));
    }
    function clear() {
      sequence++; controller?.abort(); controller = null; report = null; page = 1;
      body.replaceChildren(); content.hidden = true; dates.textContent = ''; subject.textContent = ''; retry.hidden = true;
      resetDetail(); summariesChanged(); refreshButton.disabled = false;
    }
    async function request(specialist,requestedPage,signal) {
      const url = new URL(endpoint.href);
      for (const [key,value] of Object.entries({period,specialist,page:requestedPage,per_page:10,...(admin ? {view:'admin',user:config.subjectId} : {})})) url.searchParams.set(key,String(value));
      const response = await fetch(url.href,{credentials:'same-origin',cache:'no-store',redirect:'error',signal,
        headers:{'X-VP3-Owner-Binding':config.ownerBinding}});
      const data = await response.json().catch(() => null);
      if (!response.ok || data?.ok !== true) throw Object.assign(new Error(data?.message || 'Usage could not be loaded. Try again.'),{status:response.status});
      if (data.ownerBinding !== config.ownerBinding || data.subject?.id !== config.subjectId)
        throw Object.assign(new Error('Your account session changed. Reload this page before viewing usage.'),{status:403});
      if (!validReport(data.report,period,specialist)) throw new Error('Usage could not be verified. Try again.');
      return data;
    }
    function failure(error) {
      if ([401,403,419].includes(error.status) || error.status === 409 && /session changed/i.test(error.message)) {
        denied = true; clear(); choice.disabled = true; filterChoice.disabled = true;
        feedback('Usage access changed. Reload this page before continuing.',true); config.onDenied?.(); return;
      }
      feedback(error.name === 'AbortError' ? 'Usage took too long to load. Try again.' : error.message,true); retry.hidden = false;
    }
    function pagination(target,value,load) {
      const nav = node('nav','','su-pagination'); nav.setAttribute('aria-label','Usage record pages');
      const previous = button('Previous',() => load(value.page - 1)), next = button('Next',() => load(value.page + 1));
      previous.disabled = value.page <= 1; next.disabled = value.page >= value.pages;
      nav.append(previous,node('span',`Page ${number(value.page)} of ${number(value.pages)} · ${number(value.total)} records`),next); target.append(nav);
    }
    function reportBody(target,value,load,groups = false) {
      target.replaceChildren(metrics(value.summary),coverage(value.summary));
      target.append(node('p','Provider estimates are separate from your VP3 token balance and provider invoices. Unpriced or unreported usage is not assumed to be free.','su-note'));
      if (value.summary.legacy_debit_entries) {
        const historicCost = costLabel({known_cost_micros:value.summary.legacy_debit_known_cost_micros || 0,unknown_cost_requests:value.summary.legacy_debit_unknown_cost_entries || 0});
        target.append(node('p',`${quantity(value.summary.legacy_debit_entries,'historical subscription debit')} · ${number(value.summary.legacy_debit_model_tokens || 0)} recorded tokens · ${historicCost} estimated historical cost. Historical estimates are kept separate from execution estimates to avoid counting an unlinked settlement twice.`,'su-note'));
      }
      if (groups) {
        if (filter === 'all') target.append(accountBalance(value.balance));
        const section = node('details','','su-details'); section.append(node('summary','By funding source'));
        const list = node('ul','','su-groups');
        for (const item of value.by_funding) {const row = node('li','','su-group'); row.append(node('strong',item.label),node('p',rowLabel(item.summary))); list.append(row);}
        section.append(list); target.append(section);
        const unattributed = value.by_specialist.find(row => row.key === 'unattributed');
        if (filter === 'all' && unattributed && (unattributed.summary.executions || unattributed.summary.cloud_tokens || unattributed.summary.legacy_debit_entries)) {
          const row = node('section','','su-group'); row.append(node('strong','Unattributed usage'),node('p',rowLabel(unattributed.summary)),
            node('p','These records cannot be reliably assigned to a specialist. They remain included in the account totals.')); target.append(row);
        }
        if (admin && filter === 'all') {
          const breakdown = node('details','','su-details'); breakdown.append(node('summary','By specialist'));
          const list = node('ul','','su-groups');
          for (const item of value.by_specialist) {const row = node('li','','su-group'); row.append(node('strong',item.label),node('p',rowLabel(item.summary))); list.append(row);}
          breakdown.append(list); target.append(breakdown);
        }
      }
      target.append(node('h4','Recorded activity'),recordList(value)); pagination(target,value.pagination,load);
    }
    async function refresh() {
      if (!context()) return false;
      const version = ++sequence; controller?.abort(); controller = new AbortController(); const local = controller;
      const timeout = setTimeout(() => local.abort(),15000); feedback('Loading usage…'); retry.hidden = true; refreshButton.disabled = true;
      try {
        const data = await request(filter,page,local.signal);
        if (version !== sequence || !context()) return false;
        report = data.report; subject.textContent = admin ? `Usage for ${data.subject.display_name}` : '';
        if (!usable()) {
          body.replaceChildren(); content.hidden = filter !== 'all'; dates.textContent = '';
          if (filter === 'all') body.append(accountBalance(report.balance));
          feedback(report.period.status === 'usage_unavailable' || report.available === false && report.period.available
            ? 'Recorded usage is unavailable. Ask an administrator to check Database Upgrade and stored accounting records.'
            : 'The current subscription period is unavailable. Choose Today, This calendar month, or All recorded time.',true);
          resetDetail(); summariesChanged(); return true;
        }
        dates.textContent = `${report.period.label} · ${report.period.start ? dateLabel(report.period.start) + ' to before ' : report.period.end ? 'Before ' : 'Through '}${dateLabel(report.period.end || report.period.as_of)} UTC`;
        if (admin) {
          filterChoice.replaceChildren(); const all = node('option','All specialists and unattributed'); all.value = 'all'; filterChoice.append(all);
          for (const item of report.by_specialist) {const option = node('option',item.label); option.value = item.key; filterChoice.append(option);}
          filterChoice.value = filter;
        }
        reportBody(body,report,value => {page = value; void refresh();},true); content.hidden = false;
        feedback(`Updated ${dateLabel(report.period.as_of)} UTC.`); summariesChanged();
        if (detailHost?.open) void loadDetail();
        return true;
      } catch (error) {if (version === sequence && context()) failure(error); return false;}
      finally {clearTimeout(timeout); if (version === sequence) refreshButton.disabled = denied;}
    }
    async function loadDetail() {
      if (!context() || !detailBody || !detailId || !usable()) return;
      const version = ++detailSequence, target = detailBody, id = detailId;
      detailController?.abort(); detailController = new AbortController(); const local = detailController;
      const timeout = setTimeout(() => local.abort(),15000); target.replaceChildren(node('p','Loading usage…','su-note'));
      try {
        const data = await request(id,detailPage,local.signal);
        if (version !== detailSequence || !context() || target !== detailBody) return;
        if (data.report.available === false || !data.report.period.available) {target.replaceChildren(node('p','This usage report is unavailable. Choose another period or try again.','su-note')); return;}
        reportBody(target,data.report,value => {detailPage = value; void loadDetail();});
      } catch (error) {
        if (version !== detailSequence || !context()) return;
        if ([401,403,419].includes(error.status) || error.status === 409) {failure(error); return;}
        target.replaceChildren(node('p',error.name === 'AbortError' ? 'Usage took too long to load.' : error.message,'su-note'),button('Retry specialist usage',() => void loadDetail()));
      } finally {clearTimeout(timeout);}
    }
    choice.addEventListener('change',() => {period = choice.value; clear(); feedback('Loading usage…'); void refresh();});
    filterChoice.addEventListener('change',() => {filter = filterChoice.value; clear(); void refresh();});
    function setAvailable(value) {
      const next = value === true && !denied;
      host.hidden = !next;
      if (active === next) return;
      active = next; clear();
      if (active) void refresh();
    }
    function mountDetail(container,id) {
      resetDetail(); detailHost = null; detailBody = null; detailId = id || '';
      if (!container || !id) return;
      detailHost = node('details','','su-panel su-details'); detailHost.dataset.specialistUsageDetail = id;
      detailBody = node('div'); detailHost.append(node('summary','Usage in this period'),detailBody); container.append(detailHost);
      detailHost.addEventListener('toggle',() => {if (detailHost?.open) void loadDetail();});
    }
    window.addEventListener('pagehide',clear);
    window.addEventListener('pageshow',() => {if (context()) void refresh();});
    return Object.freeze({refresh,setAvailable,mountDetail,rowLabel:id => {
      const summary = context() && usable() && report.by_specialist.find(row => row.key === id)?.summary;
      return summary ? rowLabel(summary) : '';
    },snapshot:() => context() ? report : null});
  }
  window.VP3SpecialistUsage = Object.freeze({create});
  const admin = window.VP3_SPECIALIST_USAGE_ADMIN;
  if (admin) {const view = create(document.getElementById('specialistUsageAdminReport'),admin); view?.setAvailable(true);}
})();
