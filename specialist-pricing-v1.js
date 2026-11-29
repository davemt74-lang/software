(() => {
  'use strict';
  const supplied = window.VP3_SPECIALIST_PRICING;
  const config = supplied ? Object.freeze({...supplied}) : null;
  const root = document.getElementById('specialistPricingPreview');
  const form = document.getElementById('packageForm');
  if (!root || !form || !config || !Number.isSafeInteger(config.packageId) || config.packageId < 0
    || typeof config.ownerBinding !== 'string' || !config.ownerBinding || !config.csrf) return;
  let endpoint;
  try { endpoint = new URL(config.endpoint,location.href); } catch (_) { return; }
  if (endpoint.origin !== location.origin || endpoint.username || endpoint.password) return;
  const sameAccount = () => window.VP3_SPECIALIST_PRICING?.ownerBinding === config.ownerBinding
    && window.VP3_SPECIALIST_PRICING?.packageId === config.packageId && window.VP3_SPECIALIST_PRICING?.csrf === config.csrf;
  const content = root.querySelector('[data-pricing-content]');
  const statuses = ['ready','incomplete','unconfigured_package','unsupported_currency','unsupported_trial','out_of_range'];
  const fields = new Map(), groupFields = new Map();
  let loaded = false, busy = false, denied = false, needsReview = false, metadata = null, savedAssumptions = null;
  let catalog = [], activeController = null, generation = 0, inputVersion = 0, displayedFingerprint = '';
  let savedStatus, changedStatus, notice, results, review, groups, modeHint, feeField, rateField, previewButton, saveButton, reviewButton;
  const node = (tag,text = '',className = '') => {
    const element = document.createElement(tag); element.textContent = text;
    if (className) element.className = className;
    return element;
  };
  const button = (label,action,className = '') => {
    const element = node('button',label,className); element.type = 'button'; element.addEventListener('click',action); return element;
  };
  const integer = value => Number.isSafeInteger(value);
  const dateLabel = value => {
    const date = new Date(value);
    return Number.isFinite(date.valueOf()) ? new Intl.DateTimeFormat(undefined,{year:'numeric',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'UTC'}).format(date) + ' UTC' : '';
  };
  const money = (value,scale = 1000000,currency = 'USD') => {
    if (!integer(value)) return 'Not calculated';
    try { return new Intl.NumberFormat(undefined,{style:'currency',currency,minimumFractionDigits:2,maximumFractionDigits:scale === 100 ? 2 : 6}).format(value / scale); }
    catch (_) { return String(currency) + ' ' + (value / scale).toFixed(2); }
  };
  const range = (low,high,scale = 1000000,currency = 'USD') => integer(low) && integer(high)
    ? money(low,scale,currency) + (low === high ? '' : ' – ' + money(high,scale,currency)) : 'Not calculated';
  const decimal = value => {
    const text = typeof value === 'string' ? value.trim() : value;
    if (text === '' || text === null || text === undefined) return null;
    if (typeof text !== 'string' || !/^\d+(?:\.\d+)?$/.test(text)) return text;
    const [whole,fraction = ''] = text.split('.');
    const tail = fraction.replace(/0+$/,'');
    return whole.replace(/^0+(?=\d)/,'') + (tail ? '.' + tail : '');
  };
  const labelFor = id => id === 'coding' ? 'Coding + App Suggestions' : catalog.find(item => item.id === id)?.label || id;
  function assumptionSignature(raw) {
    return JSON.stringify([decimal(raw?.included_compute_monthly),decimal(raw?.shared_overhead_monthly),
      catalog.map(item => [item.id,decimal(raw?.extra_group_compute_monthly?.[item.id])]),
      raw?.commercial_mode || null,decimal(raw?.commercial_rate_percent),decimal(raw?.fixed_fee_monthly)]);
  }
  function contextSignature(value) {
    return JSON.stringify([decimal(String(value?.extra_slot_limit ?? '')), [...(value?.eligible_groups || [])].sort(),
      decimal(String(value?.monthly_price_cents ?? '')),decimal(String(value?.annual_price_cents ?? '')),value?.is_trial === true]);
  }
  function draftContext() {
    const value = name => form.elements.namedItem(name)?.value ?? '';
    return {extra_slot_limit:value('specialist_slots').trim() || null,
      eligible_groups:catalog.filter(item => form.elements.namedItem('specialist_eligible[specialist.' + item.id + '.access]')?.checked).map(item => item.id),
      monthly_price_cents:value('monthly_price_cents'),annual_price_cents:value('annual_price_cents'),
      is_trial:form.elements.namedItem('is_trial')?.checked === true};
  }
  function rawAssumptions() {
    const value = key => fields.get(key)?.value.trim() || null;
    const extra = {};
    for (const item of catalog) extra[item.id] = groupFields.has(item.id)
      ? groupFields.get(item.id).input.value.trim() || null : savedAssumptions?.extra_group_compute_monthly?.[item.id] ?? null;
    return {included_compute_monthly:value('included_compute_monthly'),shared_overhead_monthly:value('shared_overhead_monthly'),
      extra_group_compute_monthly:extra,commercial_mode:value('commercial_mode'),
      commercial_rate_percent:value('commercial_rate_percent'),fixed_fee_monthly:value('fixed_fee_monthly')};
  }
  const fingerprint = (raw,context) => assumptionSignature(raw) + contextSignature(context);
  const currentFingerprint = () => fingerprint(rawAssumptions(),draftContext());
  function feedback(message,error = false) {
    if (!notice) return;
    notice.textContent = message; notice.classList.toggle('is-error',error);
  }
  function syncControls() {
    if (!loaded || denied) return;
    const dirty = assumptionSignature(rawAssumptions()) !== assumptionSignature(savedAssumptions);
    savedStatus.textContent = (metadata.plan.saved ? 'Saved assumptions' + (metadata.plan.saved_at ? ' · ' + dateLabel(metadata.plan.saved_at) : '') : 'No assumptions saved')
      + (dirty ? ' · Unsaved assumption changes' : '');
    const draft = draftContext(), eligible = new Set(draft.eligible_groups);
    for (const [id,row] of groupFields) row.label.hidden = !eligible.has(id);
    groups.hidden = !catalog.some(item => !item.admin_only && eligible.has(item.id));
    const mode = fields.get('commercial_mode').value;
    feeField.hidden = mode !== 'fixed_fee'; rateField.hidden = !['markup','margin'].includes(mode);
    modeHint.textContent = ({fixed_fee:'Preview price = modeled monthly cost + fixed monthly VP3 fee.',
      markup:'Preview price = modeled monthly cost × (1 + markup rate).',
      margin:'Preview price = modeled monthly cost ÷ (1 − margin rate). The target margin must be below 100%.'})[mode]
      || 'Choose one pricing method. No commission percentage is assumed.';
    const stale = displayedFingerprint && displayedFingerprint !== currentFingerprint();
    results.hidden = Boolean(stale) || !displayedFingerprint;
    changedStatus.textContent = stale ? 'Inputs changed. Select Preview to recalculate; your package edits are still here.'
      : contextSignature(draft) !== contextSignature(metadata.package) ? 'The preview can use your unsaved package inputs. Saving assumptions does not save those package edits.' : '';
    previewButton.disabled = busy; reviewButton.disabled = busy;
    saveButton.disabled = busy || config.packageId === 0 || needsReview || metadata.package.currency !== 'USD';
    root.setAttribute('aria-busy',String(busy));
  }
  function createField(label,key,hint = '') {
    const wrapper = node('label',label,'sp-field'), input = node('input');
    input.type = 'text'; input.inputMode = 'decimal'; input.autocomplete = 'off'; input.maxLength = 32;
    input.dataset.pricingField = key;
    wrapper.append(input); if (hint) wrapper.append(node('small',hint));
    fields.set(key,input); return wrapper;
  }
  function setAssumptions(raw) {
    for (const [key,input] of fields) input.value = raw?.[key] ?? '';
    for (const [id,row] of groupFields) row.input.value = raw?.extra_group_compute_monthly?.[id] ?? '';
  }
  function build() {
    content.replaceChildren(node('p','Plan monthly specialist pricing without changing package prices, limits or billing.','sp-note'));
    savedStatus = node('p','','sp-saved'); changedStatus = node('p','','sp-note');
    content.append(savedStatus,changedStatus);
    const baseFields = node('div','','sp-fields');
    baseFields.append(createField('Included specialist compute · USD/month','included_compute_monthly','Combined monthly estimate for included operating specialists.'),
      createField('Shared overhead · USD/month','shared_overhead_monthly','Enter an explicit estimate, including zero when appropriate.'));
    content.append(baseFields);
    groups = node('section'); groups.append(node('h3','Eligible extra-group compute · USD/month'));
    groups.append(node('p','Estimate each eligible group at its modeled monthly usage. Hidden group estimates remain in your draft when eligibility changes.','sp-note'));
    const groupGrid = node('div','','sp-fields');
    for (const item of catalog) {
      if (item.admin_only) continue;
      const wrapper = node('label',labelFor(item.id),'sp-field'), input = node('input');
      input.type = 'text'; input.inputMode = 'decimal'; input.autocomplete = 'off'; input.maxLength = 32;
      input.dataset.pricingGroup = item.id; wrapper.append(input); groupGrid.append(wrapper);
      groupFields.set(item.id,{label:wrapper,input});
    }
    groups.append(groupGrid); content.append(groups);
    content.append(node('p','Coding and App Suggestions share one slot group. Agent Development is administrator-only and is excluded from this customer package model.','sp-note'));
    const commercial = node('section','','sp-commercial');
    commercial.append(node('h3','VP3 pricing assumption'));
    const method = node('label','Pricing method','sp-field'), select = node('select');
    select.dataset.pricingField = 'commercial_mode'; fields.set('commercial_mode',select);
    for (const [value,label] of [['','Choose a method'],['fixed_fee','Fixed monthly VP3 fee'],['markup','Markup on modeled cost'],['margin','Target margin on preview price']]) {
      const option = node('option',label); option.value = value; select.append(option);
    }
    method.append(select); commercial.append(method);
    const commercialFields = node('div','','sp-fields');
    feeField = createField('Fixed VP3 fee · USD/month','fixed_fee_monthly');
    rateField = createField('Markup or target margin · %','commercial_rate_percent');
    commercialFields.append(feeField,rateField); modeHint = node('p','','sp-note');
    commercial.append(commercialFields,modeHint); content.append(commercial);
    const actions = node('div','','sp-actions');
    previewButton = button('Preview',() => void perform('preview'),'sp-primary');
    saveButton = button('Save assumptions',() => void perform('save'));
    reviewButton = button('Review saved assumptions',() => void perform('load',true));
    actions.append(previewButton,saveButton,reviewButton); content.append(actions);
    if (config.packageId === 0) content.append(node('p','Create the package before saving assumptions. You can preview this draft now.','sp-note'));
    notice = node('p','','sp-status'); notice.setAttribute('role','status'); notice.setAttribute('aria-live','polite');
    review = node('details','','sp-review'); review.hidden = true;
    results = node('section','','sp-results'); results.hidden = true; results.dataset.pricingResults = '';
    content.append(notice,review,results);
    content.addEventListener('input',() => {if (loaded && !denied) {inputVersion++; syncControls();}});
    content.addEventListener('change',() => {if (loaded && !denied) {inputVersion++; syncControls();}});
  }
  function showSavedReview() {
    review.replaceChildren(node('summary','Latest saved assumptions')); review.hidden = false; review.open = true;
    const list = node('dl');
    const packageValues = [['Saved monthly package price',money(metadata.package.monthly_price_cents,100,metadata.package.currency) + '/month'],
      ['Saved annual package price',metadata.package.annual_price_cents > 0 || metadata.package.monthly_price_cents === 0
        ? money(metadata.package.annual_price_cents,100,metadata.package.currency) + '/year' : 'No annual price available'],
      ['Saved extra-slot allowance',metadata.package.slots_configured ? String(metadata.package.extra_slot_limit) : 'Unconfigured'],
      ['Saved eligible groups',metadata.package.eligible_groups.map(labelFor).join(', ') || 'None']];
    for (const [label,value] of packageValues) {
      const row = node('div'); row.append(node('dt',label),node('dd',value)); list.append(row);
    }
    const raw = metadata.plan.assumptions;
    const rows = [['Included compute',raw.included_compute_monthly],['Shared overhead',raw.shared_overhead_monthly],
      ...catalog.filter(item => !item.admin_only).map(item => [item.label,raw.extra_group_compute_monthly?.[item.id]])];
    for (const [label,value] of rows) {
      const row = node('div'); row.append(node('dt',label),node('dd',value === null || value === undefined ? 'Unknown' : 'USD ' + value + '/month')); list.append(row);
    }
    const method = node('div');
    method.append(node('dt','Pricing method'),node('dd',({fixed_fee:'Fixed monthly VP3 fee',markup:'Markup on modeled cost',margin:'Target margin on preview price'})[raw.commercial_mode] || 'Unknown')); list.append(method);
    const rate = node('div');
    rate.append(node('dt',raw.commercial_mode === 'fixed_fee' ? 'Fixed monthly fee' : 'Rate'),
      node('dd',raw.commercial_mode === 'fixed_fee' ? (raw.fixed_fee_monthly === null ? 'Unknown' : 'USD ' + raw.fixed_fee_monthly + '/month')
        : raw.commercial_rate_percent === null ? 'Unknown' : raw.commercial_rate_percent + '%')); list.append(rate);
    review.append(list,button('Use saved assumptions',() => {
      setAssumptions(metadata.plan.assumptions); inputVersion++; syncControls();
      feedback('Saved assumptions loaded into this draft. Package edits are unchanged.');
    }));
  }
  function metric(label,value,note = '') {
    const row = node('div','','sp-metric'), amount = node('dd',value);
    if (note) amount.append(node('small',note)); row.append(node('dt',label),amount); return row;
  }
  function render(data,raw) {
    const value = data.preview;
    results.replaceChildren(node('h3','Monthly pricing preview · USD'));
    results.dataset.pricingStatus = value.status;
    results.append(node('p','Monthly USD planning only. Annual prices are informational; weekly and one-time billing are not modeled.','sp-note'));
    if (data.uses_package_draft) results.append(node('p','Uses unsaved package inputs. The saved package remains unchanged.','sp-note'));
    const messages = {incomplete:'Add the missing assumptions to calculate a price. Blank estimates are unknown; explicit zero is valid.',
      unconfigured_package:'Set a finite extra-specialist allowance to preview this package.',
      unsupported_currency:'This calculator supports USD monthly assumptions. The configured package currency is unsupported; no price or currency conversion is calculated.',
      unsupported_trial:'Trial packages are not modeled as recurring monthly pricing.',
      out_of_range:'These assumptions exceed the supported calculation range. Reduce the estimates or rate.'};
    if (value.status !== 'ready') {
      results.append(node('p',messages[value.status],'sp-status'));
      if (value.status === 'incomplete' && value.missing_fields?.length) {
        const missing = node('ul','','sp-missing');
        const names = {included_compute_monthly:'Included specialist compute',shared_overhead_monthly:'Shared overhead',
          commercial_mode:'Pricing method',commercial_rate_percent:'Markup or target margin',fixed_fee_monthly:'Fixed monthly VP3 fee'};
        for (const key of value.missing_fields) {
          const id = String(key).replace(/^extra_group_compute_monthly[.:]/,'');
          missing.append(node('li',names[key] || (catalog.some(item => item.id === id) ? labelFor(id) + ' monthly estimate' : 'Required estimate: ' + key)));
        }
        results.append(missing);
      }
    } else {
      const totals = node('dl','','sp-metrics');
      totals.append(metric('Modeled monthly cost',range(value.cost.total_low_micros,value.cost.total_high_micros)),
        metric('Modeled package price',range(value.price.low_cents,value.price.high_cents,100),'Final prices round upward to a whole cent.'),
        metric('Entered price less modeled cost',range(value.comparison.current_contribution_low_micros,value.comparison.current_contribution_high_micros),'Uses the package price entered in this editor.'));
      results.append(totals);
      results.append(node('p','Models ' + value.scope.modeled_slots + ' of ' + value.scope.eligible_groups.length
        + ' eligible customer groups at full slot capacity. These selection scenarios use your estimates; they are not observed spending or guaranteed bounds.','sp-note'));
      const scenarios = node('div','','sp-scenarios');
      for (const [key,title] of [['low','Lower-cost selection'],['high','Higher-cost selection']]) {
        const section = node('section','','sp-scenario');
        section.append(node('h4',title),node('p',(value.cost[key + '_groups'] || []).map(labelFor).join(', ') || 'No extra groups'),
          node('p','Extra-group compute: ' + money(value.cost['extra_' + key + '_micros']) + '/month'),
          node('p','Included compute: ' + money(value.cost.included_compute_micros) + ' · Shared overhead: ' + money(value.cost.shared_overhead_micros)),
          node('p','Modeled package price: ' + money(value.price[key + '_cents'],100) + '/month'),
          node('p','Modeled VP3 contribution: ' + money(value.price['contribution_' + key + '_micros']) + '/month'));
        scenarios.append(section);
      }
      results.append(scenarios);
    }
    const context = data.preview_context, currency = data.package.currency;
    const comparison = node('dl','','sp-metrics');
    comparison.append(metric('Saved package price',money(data.package.monthly_price_cents,100,currency) + '/month'),
      metric(data.uses_package_draft ? 'Entered package price · unsaved' : 'Current package price',money(context.monthly_price_cents,100,currency) + '/month'),
      metric('Annual package price · informational',value.comparison.annual_available === null ? 'Not compared for this model'
        : value.comparison.annual_available ? money(context.annual_price_cents,100,currency) + '/year' : 'No annual price available',
        'Annual compute is not inferred from this monthly model.'));
    results.append(comparison);
    displayedFingerprint = fingerprint(raw,data.preview_context); syncControls();
  }
  function validResponse(data) {
    return data?.ok === true && data.protocol === 'specialist_pricing_v1'
      && data.package?.id === config.packageId && typeof data.package.revision === 'string'
      && data.plan && typeof data.plan.revision === 'string' && data.plan.assumptions
      && typeof data.plan.assumptions.extra_group_compute_monthly === 'object'
      && Array.isArray(data.catalog) && data.catalog.length <= 30
      && data.catalog.every(item => typeof item.id === 'string' && /^[a-z][a-z0-9-]{0,47}$/.test(item.id) && typeof item.label === 'string' && typeof item.admin_only === 'boolean')
      && new Set(data.catalog.map(item => item.id)).size === data.catalog.length
      && statuses.includes(data.preview?.status) && data.preview.currency === 'USD' && data.preview.period === 'month'
      && data.preview.scope && Array.isArray(data.preview.scope.eligible_groups)
      && data.preview.cost && data.preview.price && data.preview.comparison && data.preview_context;
  }
  function quarantine(message = 'Pricing access changed. Reload this page before continuing.') {
    denied = true; metadata = null; savedAssumptions = null; catalog = []; displayedFingerprint = '';
    fields.clear(); groupFields.clear(); content.replaceChildren(node('p',message,'sp-status is-error'));
    root.removeAttribute('aria-busy');
  }
  async function perform(action,reviewCurrent = false) {
    if (busy || denied || action !== 'load' && !loaded || action === 'save' && (config.packageId === 0 || needsReview)) return;
    if (!sameAccount()) {quarantine(); return;}
    busy = true; const version = ++generation, startedInputVersion = inputVersion;
    const raw = loaded ? rawAssumptions() : null, draft = loaded ? draftContext() : null;
    const controller = new AbortController(); activeController = controller;
    const timeout = setTimeout(() => controller.abort(),15000);
    if (loaded) {feedback(action === 'save' ? 'Saving assumptions…' : 'Loading preview…'); syncControls();}
    else content.replaceChildren(node('p','Loading saved assumptions…','sp-status'));
    try {
      const url = new URL(endpoint.href), options = {credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
        headers:{'X-VP3-Owner-Binding':config.ownerBinding}};
      if (action === 'load') url.searchParams.set('package_id',String(config.packageId));
      else {
        options.method = 'POST'; options.headers['Content-Type'] = 'application/json'; options.headers['X-CSRF-Token'] = config.csrf;
        options.body = JSON.stringify({action,package_id:config.packageId,ownerBinding:config.ownerBinding,csrf_token:config.csrf,assumptions:raw,
          ...(action === 'preview' ? {draft} : {revision:metadata.plan.revision,package_revision:metadata.package.revision})});
      }
      const response = await fetch(url.href,options), data = await response.json().catch(() => null);
      if (!sameAccount()) {quarantine(); return;}
      if (!response.ok || data?.ok !== true) throw Object.assign(new Error(data?.message || 'Pricing assumptions could not be loaded. Try again.'),{status:response.status});
      if (version !== generation || denied) return;
      if (data.ownerBinding !== config.ownerBinding || data.package?.id !== config.packageId)
        throw Object.assign(new Error('Your account session changed.'),{status:403});
      if (!validResponse(data)) throw new Error('Pricing results could not be verified. Try again.');
      const changedSource = loaded && action === 'preview'
        && (metadata.plan.revision !== data.plan.revision || metadata.package.revision !== data.package.revision);
      if (changedSource) needsReview = true;
      if (!loaded || action === 'save' || action === 'load' && reviewCurrent) metadata = data;
      if (!loaded) {catalog = data.catalog; savedAssumptions = data.plan.assumptions; build(); setAssumptions(savedAssumptions); loaded = true;}
      else if (action === 'save' || action === 'load') savedAssumptions = data.plan.assumptions;
      if (action === 'load' && reviewCurrent) {needsReview = false; showSavedReview();}
      const resultRaw = action === 'preview' ? raw : data.plan.assumptions;
      render(data,resultRaw);
      if (action === 'save') feedback(startedInputVersion === inputVersion ? 'Assumptions saved. Package prices and limits are unchanged.'
        : 'The submitted assumptions were saved. Your newer edits are still unsaved.');
      else if (reviewCurrent) feedback('Current saved assumptions reviewed. Your draft and package edits are unchanged.');
      else feedback(changedSource ? 'Saved assumptions or package values changed. Review saved assumptions before saving; your edits are preserved.'
        : startedInputVersion !== inputVersion ? 'Your inputs changed while loading. Select Preview to recalculate.' : 'Preview loaded. No package price or billing change was made.',changedSource);
    } catch (error) {
      if (version !== generation || denied) return;
      if ([401,403,419].includes(error.status) || error.status === 409 && /session changed/i.test(error.message)) {quarantine(); return;}
      const message = error.name === 'AbortError' ? 'The request timed out. Your edits are preserved. Try again.' : error.message;
      if (loaded) {
        if (action === 'save' && error.status === 409) {needsReview = true; feedback(message + ' Review saved assumptions before retrying; your edits are preserved.',true);}
        else feedback(message,true);
      } else content.replaceChildren(node('p',message,'sp-status is-error'),button('Retry loading assumptions',() => void perform('load')));
    } finally {clearTimeout(timeout); if (version === generation) {busy = false; activeController = null; syncControls();}}
  }
  form.addEventListener('input',event => {
    if (!loaded || denied || root.contains(event.target)) return;
    if (['specialist_slots','monthly_price_cents','annual_price_cents','is_trial'].includes(event.target.name)
      || event.target.name?.startsWith('specialist_eligible[')) {inputVersion++; syncControls();}
  });
  form.addEventListener('change',event => {
    if (!loaded || denied || root.contains(event.target)) return;
    if (event.target.name === 'is_trial' || event.target.name?.startsWith('specialist_eligible[')) {inputVersion++; syncControls();}
  });
  root.addEventListener('toggle',() => {if (root.open && !loaded && !busy && !denied) void perform('load');});
  root.addEventListener('keydown',event => {
    if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault();
  });
  window.addEventListener('pagehide',() => {
    generation++; activeController?.abort();
    quarantine('Reload this page to reopen pricing assumptions.');
  });
  if (root.open) void perform('load');
})();
