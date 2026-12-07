(() => {
  'use strict';
  if (window.VP3SpecialistManagement) return;
  const cfg = window.STONEFELLOW_SPECIALIST_MANAGEMENT;
  if (!cfg?.endpoint || !cfg.csrf || typeof cfg.ownerBinding !== 'string' || !cfg.ownerBinding) return;
  const endpoint = new URL(cfg.endpoint, location.href);
  if (endpoint.origin !== location.origin || endpoint.username || endpoint.password) return;

  let state = null, selected = '', busy = false, loading = false, epoch = 0, loadedAt = 0, refreshTimer = 0;
  let participantActor = 0, accessDenied = false;
  const ownerContext = () => !accessDenied && participantActor <= 0 && !window.VP3ParticipantContinuity?.selectedContext?.();
  let host, catalog, detail, notice, retry, plan, groups, usageView;
  const query = new URLSearchParams(location.search);
  let requestedEditor = query.get('edit_specialist') || (query.get('specialist') === 'annotation' ? 'annotation' : '');
  const rows = new Map(), drafts = new Map(), pendingEnabled = new Map();
  const modes = new Map([['on_request','When asked'],['proactive','Proactive']]);
  const reasonLabels = {
    disabled:'Turned off',user_disabled:'Turned off',admin_disabled:'Unavailable from the administrator',
    platform_disabled:'Unavailable from the administrator',package_required:'Not included in your package',
    account_disabled:'Disabled by the administrator for this account',permission_unavailable:'Not permitted for this account',
    capability_unavailable:'This feature is not available for your account',no_extra_slots:'Your package has no extra specialist slots',
    slots_exceeded:'Your selected specialists exceed the package allowance',slot_limit_required:'Your package needs an explicit specialist allowance',
    package_unavailable:'Not included in your package',not_entitled:'Not included in your package',
    slots_full:'All extra specialist slots are in use',slot_limit:'All extra specialist slots are in use',
    needs_connection:'Connection needed',connection_required:'Connection needed',permission_required:'Permission needed',
    usage_exhausted:'Usage allowance reached',budget_exhausted:'Usage allowance reached',
    upgrade_required:'Specialist settings need a system update',schema_unavailable:'Specialist settings need a system update'
  };
  const el = (tag, text = '', className = '') => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    if (className) node.className = className;
    return node;
  };
  const button = (text, action, className = '') => {
    const node = el('button', text, className); node.type = 'button';
    node.addEventListener('click', action); return node;
  };
  const rowFor = id => state?.specialists.find(item => item.id === id);
  const nameFor = item => item?.display_name || item?.label || 'Specialist';
  const preferenceName = item => typeof item?.custom_name === 'string' ? item.custom_name : item?.display_name || '';
  const reasonFor = item => reasonLabels[item?.reason] || (item?.reason ? 'Currently unavailable' : '');
  const enabledCopy = item => item.active ? (modes.get(item.activity_mode) || 'Enabled')
    : item.enabled ? (reasonFor(item) || 'Paused') : (item.available ? 'Off' : reasonFor(item) || 'Unavailable');

  function feedback(message = '', error = false) {
    if (!notice) return;
    notice.textContent = message;
    notice.classList.toggle('is-error', error);
  }
  async function request(input = {}, post = false) {
    if (!ownerContext()) throw Object.assign(new Error('Specialist settings are available in your own Agent chat.'),{status:403});
    const url = new URL(endpoint.href);
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    const options = {credentials:'same-origin',cache:'no-store',signal:controller.signal,
      headers:{'X-VP3-Owner-Binding':cfg.ownerBinding}};
    if (post) {
      options.method = 'POST';
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CSRF-Token'] = cfg.csrf;
      options.body = JSON.stringify({...input,csrf_token:cfg.csrf,ownerBinding:cfg.ownerBinding});
    } else for (const [key,value] of Object.entries(input)) url.searchParams.set(key,String(value));
    try {
      const response = await fetch(url.href,options);
      const data = await response.json().catch(() => null);
      if (!response.ok || data?.ok !== true) {
        const error = new Error(data?.message || data?.error || 'Specialist settings could not be loaded. Try again.');
        error.status = response.status;
        throw error;
      }
      if (data.ownerBinding !== cfg.ownerBinding) throw Object.assign(new Error('Your account changed. Reload this page before editing specialists.'),{status:403});
      if (!ownerContext()) throw new Error('Specialist settings are available in your own Agent chat.');
      return data;
    } catch (error) {
      if ([401,403,419].includes(error?.status) || error?.status === 409 && /Your account session changed\./.test(error.message)) {
        accessDenied = true;
        state = null;
        window.VP3ChatSpecialists?.setRoster?.(null,cfg.ownerBinding);
        renderCatalog(); renderDetail();
      }
      if (error?.name === 'AbortError') throw new Error('The request timed out. Your draft is preserved. Refresh before retrying a save.');
      throw error;
    } finally { clearTimeout(timeout); }
  }
  function validate(next) {
    return next?.contract === 'vp3.specialist-management.v1' && typeof next.ready === 'boolean'
      && typeof next.revision === 'string' && Array.isArray(next.specialists) && next.specialists.length <= 100
      && new Set(next.specialists.map(item => item?.id)).size === next.specialists.length
      && next.specialists.every(item => typeof item?.id === 'string' && /^[a-z][a-z0-9-]{0,47}$/.test(item.id)
        && typeof item.label === 'string' && ['basic','base','extra'].includes(item.kind)
        && ['enabled','available','active','rail_visible'].every(key => typeof item[key] === 'boolean')
        && modes.has(item.activity_mode));
  }
  function apply(next) {
    if (!validate(next)) throw new Error('Specialist settings could not be verified. Refresh and try again.');
    state = next;
    loadedAt = Date.now();
    window.dispatchEvent(new CustomEvent('vp3:specialist-management-updated',{detail:{state,ownerBinding:cfg.ownerBinding}}));
    renderCatalog();
    renderDetail();
    if (requestedEditor && host && window.VP3ChatSettings && ownerContext()) {
      const id = requestedEditor;
      requestedEditor = '';
      if (rowFor(id)) openSpecialist(id);
    }
  }
  async function refresh({quiet = false} = {}) {
    if (busy || loading || !ownerContext()) return false;
    const version = ++epoch;
    loading = true;
    if (!quiet) feedback('Loading specialists…');
    try {
      const data = await request();
      if (version !== epoch) return false;
      apply(data.state);
      retry.hidden = true;
      if (!quiet) feedback(state.ready ? '' : 'Specialist management needs a system update. Your saved choices are preserved.');
      return true;
    } catch (error) {
      if (version !== epoch) return false;
      feedback(error instanceof Error ? error.message : 'Could not load specialists.',true);
      retry.hidden = accessDenied;
      if ([401,403,419].includes(error.status)) {
        window.VP3ChatSpecialists?.setRoster?.(null,cfg.ownerBinding);
        state = null;
        renderCatalog(); renderDetail();
      }
      return false;
    } finally { if (version === epoch) loading = false; }
  }
  function setBusy(value) {
    busy = value;
    host?.setAttribute('aria-busy',String(value));
    renderCatalog();
    if (detail) detail.querySelectorAll('input,select,textarea,button').forEach(node => {
      if (node.closest('.su-panel')) return;
      node.disabled = value || node.dataset.unavailable === 'true';
    });
    if (!value) renderDetail();
  }
  async function update(id, changes, revision, after) {
    if (busy || !state?.ready) return false;
    epoch++; loading = false; setBusy(true); feedback('Saving specialist settings…');
    try {
      const data = await request({action:'update',specialist:id,revision,changes},true);
      apply(data.state);
      if (after) after();
      feedback('Specialist settings saved.');
      return true;
    } catch (error) {
      if (error.status === 409 && drafts.has(id)) drafts.get(id).preferenceConflict = true;
      feedback(error instanceof Error ? error.message : 'Could not save specialist settings. Your draft is preserved.',true);
      return false;
    } finally { setBusy(false); }
  }
  function renderCatalog() {
    if (!catalog) return;
    const currentState = ownerContext() ? state : null;
    usageView?.setAvailable(Boolean(currentState));
    const availableIds = new Set(currentState?.specialists.map(item => item.id) || []);
    for (const [id,row] of rows) if (!availableIds.has(id)) {row.root.remove(); rows.delete(id);}
    plan.replaceChildren();
    if (currentState) {
      plan.append(el('strong',currentState.package?.name || 'Your package'));
      const slots = currentState.slots || {};
      const used = Number.isSafeInteger(slots.selected) ? slots.selected : Number.isSafeInteger(slots.used) ? slots.used : 0;
      const capacity = Number.isSafeInteger(slots.limit) ? `${used} of ${slots.limit} extra specialist slots selected`
        : `${used} extra specialists selected`;
      plan.append(el('span',capacity));
      if (slots.legacy) plan.append(el('small','Your existing specialist access is preserved.'));
      const usage = currentState.usage;
      if (usage?.unit === 'tokens' && Number.isSafeInteger(usage.used) && usage.used >= 0) {
        const number = value => value.toLocaleString();
        if (usage.unlimited === true) plan.append(el('small',`Shared AI usage: ${number(usage.used)} tokens used · Unlimited allowance`));
        else if (Number.isSafeInteger(usage.allowance) && usage.allowance >= 0
          && Number.isSafeInteger(usage.remaining) && usage.remaining >= 0) {
          plan.append(el('small',`Shared AI usage: ${number(usage.used)} of ${number(usage.allowance)} tokens used · ${number(usage.remaining)} available`));
        }
      }
    }
    plan.hidden = !currentState;
    for (const kind of ['base','extra']) groups[kind].section.hidden = !currentState?.specialists.some(item => (item.kind === 'extra' ? 'extra' : 'base') === kind);
    for (const item of currentState?.specialists || []) {
      let row = rows.get(item.id);
      if (!row) {
        const root = el('div','','sm1-row');
        root.dataset.specialistId = item.id;
        const title = el('strong'), type = el('span','','sm1-type'), status = el('span','','sm1-row-status'), usage = el('span','','su-row-summary');
        usage.dataset.specialistUsageSummary = item.id;
        const open = button('',() => openSpecialist(item.id),'sm1-row-open');
        open.append(title,type,status,usage);
        const label = el('label','','sm1-toggle');
        const input = document.createElement('input'); input.type = 'checkbox'; input.setAttribute('role','switch');
        input.dataset.specialistToggle = item.id;
        const toggleText = el('span','','sm1-sr-only');
        label.append(toggleText,input);
        input.addEventListener('change',() => {
          const current = rowFor(item.id), requested = input.checked;
          if (!current) return;
          pendingEnabled.set(item.id,requested);
          void update(item.id,{enabled:requested},state.revision).finally(() => {
            pendingEnabled.delete(item.id); renderCatalog();
          });
        });
        root.append(open,label);
        row = {root,title,type,status,usage,input,toggleText}; rows.set(item.id,row);
      }
      row.title.textContent = nameFor(item);
      row.type.textContent = item.label;
      row.type.hidden = nameFor(item) === item.label;
      row.status.textContent = pendingEnabled.has(item.id) ? 'Saving…' : enabledCopy(item);
      row.usage.textContent = usageView?.rowLabel(item.id) || '';
      row.input.checked = pendingEnabled.has(item.id) ? pendingEnabled.get(item.id) : item.enabled === true;
      row.input.disabled = busy || !state.ready || (!item.available && !item.enabled);
      row.toggleText.textContent = 'Enable ' + nameFor(item) + (nameFor(item) !== item.label ? ' (' + item.label + ')' : '');
      const group = groups[item.kind === 'extra' ? 'extra' : 'base'];
      if (row.root.parentNode !== group.list) group.list.append(row.root);
    }
  }
  function draftFor(item) {
    let draft = drafts.get(item.id);
    if (!draft) {
      draft = {name:preferenceName(item),mode:item.activity_mode || 'on_request',
        savedName:preferenceName(item),savedMode:item.activity_mode || 'on_request',photo:item.photo_asset_id || 0,savedPhoto:item.photo_asset_id || 0,preferenceRevision:state.revision,
        preferenceConflict:false,soul:null,soulText:'',history:[],soulDirty:false,soulConflict:false,soulLoading:false};
      drafts.set(item.id,draft);
    }
    if (!preferenceDirty(draft) && !draft.preferenceConflict) {
      const changed = draft.savedName !== preferenceName(item) || draft.savedMode !== (item.activity_mode || 'on_request') || draft.savedPhoto !== (item.photo_asset_id || 0);
      if (changed && selected === item.id && detail?.dataset.specialistId === item.id) draft.preferenceConflict = true;
      else {
        draft.name = draft.savedName = preferenceName(item);
        draft.mode = draft.savedMode = item.activity_mode || 'on_request';
        draft.photo = draft.savedPhoto = item.photo_asset_id || 0;
        draft.preferenceRevision = state.revision;
      }
    }
    return draft;
  }
  const preferenceDirty = draft => draft.name !== draft.savedName || draft.mode !== draft.savedMode || draft.photo !== draft.savedPhoto;
  function autoSize(textarea) { textarea.style.height = 'auto'; textarea.style.height = `${Math.max(140,textarea.scrollHeight)}px`; }
  function renderDetail() {
    if (!detail) return;
    if (!ownerContext()) {usageView?.mountDetail(null,''); detail.replaceChildren(); detail.dataset.specialistId = ''; detail.hidden = true; return;}
    catalog.hidden = Boolean(selected); detail.hidden = !selected;
    if (!selected) {usageView?.mountDetail(null,''); return;}
    const item = rowFor(selected);
    if (!item) { detail.replaceChildren(button('Back to specialists',() => openSpecialist(''))); return; }
    const draft = draftFor(item);
    // Background refreshes must not replace focused controls or the owner's draft.
    if (detail.dataset.specialistId === selected && detail.querySelector('[data-sm1-form]')) {
      detail.querySelector('[data-sm1-heading]').textContent = nameFor(item);
      detail.querySelector('[data-sm1-type]').textContent = item.label + ' · ' + (item.kind !== 'extra' ? 'Included' : 'Extra specialist');
      detail.querySelector('[data-sm1-mode-status]').textContent = enabledCopy(item);
      showPhoto(draft); refreshDetailButtons(draft); return;
    }
    detail.dataset.specialistId = selected; detail.replaceChildren();
    detail.append(button('← All specialists',() => openSpecialist(''),'sm1-back'));
    const heading = el('h3',nameFor(item)); heading.dataset.sm1Heading = ''; heading.tabIndex = -1;
    const type = el('p',item.label + ' · ' + (item.kind !== 'extra' ? 'Included' : 'Extra specialist'),'sm1-type'); type.dataset.sm1Type = '';
    const modeStatus = el('p',enabledCopy(item),'sm1-detail-status'); modeStatus.dataset.sm1ModeStatus = '';
    detail.append(heading,type,modeStatus);
    if(item.id==='annotation'){const history=document.createElement('a');history.textContent='Open saved annotations in a new tab';const target=new URL(location.href);target.searchParams.delete('specialist');target.searchParams.set('annotation_history','1');history.href=target.href;history.target='_blank';history.rel='noopener noreferrer';detail.append(history);}
    usageView?.mountDetail(detail,item.id);
    const form = el('form','','sm1-preferences'); form.dataset.sm1Form = '';
    const nameLabel = el('label','Specialist name','sm1-field');
    const name = document.createElement('input'); name.type = 'text'; name.maxLength = 60; name.value = draft.name; name.placeholder = item.label;
    name.name = 'display_name'; name.autocomplete = 'off'; name.dataset.sm1Name = '';
    name.addEventListener('input',() => {draft.name = name.value; refreshDetailButtons(draft);}); nameLabel.append(name);
    const activityLabel = el('label','Activity','sm1-field');
    const activity = document.createElement('select'); activity.name = 'activity_mode';
    for (const [value,label] of modes) {const option = el('option',label); option.value = value; activity.append(option);}
    activity.value = draft.mode;
    activity.addEventListener('change',() => {draft.mode = activity.value; refreshDetailButtons(draft);}); activityLabel.append(activity);
    const save = el('button','Save preferences','sm1-primary'); save.type = 'submit'; save.dataset.sm1SavePreferences = '';
    form.append(nameLabel,activityLabel,el('p','Changing the name or instructions does not enable this specialist.','sm1-help'));
    const conflict = el('div','','sm1-conflict'); conflict.dataset.sm1PreferenceConflict = ''; conflict.hidden = true;
    conflict.append(el('p','The saved settings changed. Your draft is preserved.'),button('Review current settings',async () => {
      if (!await refresh()) return;
      const current = rowFor(item.id); if (!current) return;
      draft.savedName = preferenceName(current); draft.savedMode = current.activity_mode || 'on_request';
      draft.savedPhoto = current.photo_asset_id || 0;
      draft.preferenceRevision = state.revision; draft.preferenceConflict = false;
      feedback(`Current saved name: ${nameFor(current)}. Activity: ${modes.get(current.activity_mode) || 'When asked'}. Your draft is still below.`);
      refreshDetailButtons(draft);
    }));
    form.append(conflict,save);
    form.addEventListener('submit',event => {
      event.preventDefault();
      if (draft.preferenceConflict || !preferenceDirty(draft)) return;
      const changes = {display_name:draft.name,activity_mode:draft.mode};
      if (draft.photo !== draft.savedPhoto) changes.photo_asset_id = draft.photo;
      void update(item.id,changes,draft.preferenceRevision,() => {
        const current = rowFor(item.id); if (!current) return;
        draft.savedName = draft.name = preferenceName(current);
        draft.savedMode = draft.mode = current.activity_mode;
        draft.savedPhoto = draft.photo = current.photo_asset_id || 0;
        draft.preferenceRevision = state.revision;
        name.value = draft.name; activity.value = draft.mode;
      });
    });
    detail.append(form);
    const photos = el('section','','sm1-soul-section');
    const image = el('img');
    image.alt = 'Specialist photo'; image.width = 64; image.height = 64;
    image.style.objectFit = 'cover';
    image.addEventListener('error',() => {image.hidden = true;});
    const pickerHost = el('div');
    const choose = button('Choose photo',() => {
      try {
        window.VP3MediaLibraryPicker.open({host:pickerHost, ownerKey:cfg.ownerId, title:'Choose specialist photo',
          endpoint:new URL('media-library-v86.php',endpoint).href,
          isCurrent:() => ownerContext() && selected === item.id && pickerHost.isConnected,
          onSelect:asset => { draft.photo = asset.id; showPhoto(draft); refreshDetailButtons(draft); return true; }});
      } catch { feedback('Could not open Media Library. Refresh and try again.',true); }
    });
    const remove = button('Remove photo',() => {draft.photo = 0; showPhoto(draft); refreshDetailButtons(draft);});
    const upload = el('a','Upload a photo in Media Library');
    upload.href = new URL('../media-library.php',endpoint).href; upload.target = '_blank'; upload.rel = 'noopener';
    photos.append(el('h4','Specialist photo'),image,choose,remove,upload,pickerHost);
    photos.classList.add('sm1-photo');
    photos.dataset.sm1Photo = '';
    form.insertBefore(photos,conflict);
    showPhoto(draft);
    const soulSection = el('section','','sm1-soul-section'); soulSection.dataset.sm1SoulSection = '';
    detail.append(soulSection);
    renderSoul(item,draft); refreshDetailButtons(draft);
  }
  function showPhoto(draft) {
    const section = detail.querySelector('[data-sm1-photo]');
    if (!section) return;
    const image = section.querySelector('img'), remove = section.querySelectorAll('button')[1];
    const id = draft.photo;
    if (image.dataset.assetId !== String(id)) {
      image.dataset.assetId = String(id); image.hidden = !id;
      if (id) image.src = new URL('../media-library-file-v86.php?id='+id,endpoint).href;
      else image.removeAttribute('src');
    }
    remove.hidden = !id;
    for (const control of Array.from(section.children).filter(node=>node.tagName === 'BUTTON')) control.disabled = busy || !state.ready;
  }
  function refreshDetailButtons(draft) {
    const ready = state?.ready === true;
    const setDisabled = (selector,disabled) => {const node = detail.querySelector(selector); if (node) {node.dataset.unavailable = String(disabled); node.disabled = busy || disabled;}};
    setDisabled('[data-sm1-save-preferences]',!ready || !preferenceDirty(draft) || draft.preferenceConflict);
    const conflict = detail.querySelector('[data-sm1-preference-conflict]'); if (conflict) conflict.hidden = !draft.preferenceConflict;
    setDisabled('[data-sm1-save-soul]',!ready || !draft.soul || !draft.soulDirty || draft.soulConflict);
    setDisabled('[data-sm1-reset-soul]',!ready || !draft.soul || draft.soulDirty || draft.soulConflict);
    const historyChoice = detail.querySelector('[data-sm1-history]');
    setDisabled('[data-sm1-restore-soul]',!ready || !draft.soul || !draft.history.length || draft.soulDirty || draft.soulConflict
      || Number(historyChoice?.value) === draft.soul?.version);
    setDisabled('[data-sm1-discard-soul]',!draft.soulDirty);
    const soulConflict = detail.querySelector('[data-sm1-soul-conflict]'); if (soulConflict) soulConflict.hidden = !draft.soulConflict;
  }
  async function readSoul(id, review = false) {
    const item = rowFor(id); if (!item) return;
    const draft = draftFor(item); if (draft.soulLoading || busy) return;
    draft.soulLoading = true;
    try {
      const data = await request({specialist:id,view:'soul'});
      if (data.specialist !== id || typeof data.soul?.content !== 'string' || typeof data.soul?.revision !== 'string') throw new Error('The private Soul could not be verified.');
      draft.soulError = '';
      draft.soul = data.soul;
      draft.history = Array.isArray(data.history) ? data.history.filter(Number.isSafeInteger) : [];
      if (!draft.soulDirty) draft.soulText = data.soul.content;
      if (review) {draft.soulConflict = false; draft.reviewedSoul = data.soul.content;}
      if (selected === id && ownerContext()) {renderSoul(item,draft); refreshDetailButtons(draft);}
    } catch (error) {
      draft.soulError = error instanceof Error ? error.message : 'Could not load this private Soul.';
      if (selected === id && ownerContext()) renderSoul(item,draft);
    } finally {draft.soulLoading = false;}
  }
  function renderSoul(item,draft) {
    const section = detail.querySelector('[data-sm1-soul-section]'); if (!section) return;
    section.replaceChildren(el('h4','Private Soul'),el('p','Instructions for how this specialist works with you.','sm1-help'));
    if (!draft.soul) {
      section.append(el('p',draft.soulError || 'Loading private instructions…','sm1-help'));
      if (draft.soulError) section.append(button('Retry loading Soul',() => void readSoul(item.id)));
      return;
    }
    const label = el('label','Specialist instructions','sm1-field');
    const text = document.createElement('textarea'); text.value = draft.soulText; text.maxLength = 24000;
    text.name = 'soul_content'; text.dataset.sm1SoulText = ''; text.rows = 7;
    text.addEventListener('input',() => {draft.soulText = text.value; draft.soulDirty = text.value !== draft.soul.content; autoSize(text); refreshDetailButtons(draft);});
    label.append(text); section.append(label);
    const conflict = el('div','','sm1-conflict'); conflict.dataset.sm1SoulConflict = ''; conflict.hidden = !draft.soulConflict;
    conflict.append(el('p','This Soul changed elsewhere. Your text is preserved.'),button('Review current Soul',() => void readSoul(item.id,true))); section.append(conflict);
    if (draft.reviewedSoul) {
      const review = el('details','','sm1-soul-review'); review.append(el('summary','Current saved Soul — compare with your draft'),el('pre',draft.reviewedSoul)); section.append(review);
    }
    const actions = el('div','','sm1-actions');
    const save = button('Save Soul',() => void mutateSoul(item.id,'soul_save',{content:draft.soulText}),'sm1-primary'); save.dataset.sm1SaveSoul = '';
    const discard = button('Discard Soul draft',() => {
      draft.soulText = draft.soul.content; draft.soulDirty = false;
      renderSoul(item,draft); refreshDetailButtons(draft);
    }); discard.dataset.sm1DiscardSoul = ''; actions.append(save,discard); section.append(actions);
    const history = el('details','','sm1-history'); history.append(el('summary','Soul history'));
    if (draft.history.length) {
      const historyLabel = el('label','Saved version','sm1-field'), select = document.createElement('select');
      select.dataset.sm1History = '';
      for (const version of draft.history) {const option = el('option',`Version ${version}${version === draft.soul.version ? ' · current' : ''}`); option.value = String(version); select.append(option);}
      select.addEventListener('change',() => refreshDetailButtons(draft));
      historyLabel.append(select); history.append(historyLabel);
      const preview = el('pre','','sm1-history-preview'); preview.hidden = true;
      const previewButton = button('Preview selected version',async () => {
        const version = Number(select.value); previewButton.disabled = true;
        try {
          const data = await request({specialist:item.id,view:'soul',version});
          if (data.specialist !== item.id || data.preview?.version !== version || typeof data.preview.content !== 'string') throw new Error('The saved Soul version could not be verified.');
          if (selected === item.id && ownerContext() && Number(select.value) === version) {preview.textContent = data.preview.content; preview.hidden = false;}
        } catch (error) {feedback(error instanceof Error ? error.message : 'Could not preview this version.',true);}
        finally {previewButton.disabled = busy;}
      });
      history.append(previewButton,preview);
      const restore = button('Restore selected version',() => void mutateSoul(item.id,'soul_restore',{version:Number(select.value)})); restore.dataset.sm1RestoreSoul = ''; history.append(restore);
    } else history.append(el('p','No saved versions yet.','sm1-help'));
    const reset = button('Reset to default Soul',() => void mutateSoul(item.id,'soul_reset')); reset.dataset.sm1ResetSoul = ''; history.append(reset);
    history.append(el('p','Save or discard an edited draft before resetting or restoring. Saved history is preserved.','sm1-help')); section.append(history);
    requestAnimationFrame(() => {if (text.isConnected) autoSize(text);});
  }
  async function mutateSoul(id,action,values = {}) {
    const draft = drafts.get(id);
    if (busy || !state?.ready || !draft?.soul || draft.soulConflict || (action !== 'soul_save' && draft.soulDirty)) return;
    setBusy(true); feedback('Saving private Soul…');
    try {
      const data = await request({action,specialist:id,revision:draft.soul.revision,...values},true);
      if (data.specialist !== id || typeof data.soul?.content !== 'string' || typeof data.soul?.revision !== 'string') throw new Error('The saved Soul could not be verified. Refresh its history before trying again.');
      draft.soul = data.soul; draft.soulText = data.soul.content; draft.soulDirty = false;
      draft.soulConflict = false; draft.reviewedSoul = ''; draft.history = Array.isArray(data.history) ? data.history.filter(Number.isSafeInteger) : [];
      if (data.state) apply(data.state);
      if (selected === id && ownerContext()) renderSoul(rowFor(id),draft);
      feedback('Private Soul saved.');
    } catch (error) {
      if (error.status === 409) draft.soulConflict = true;
      feedback(error instanceof Error ? error.message : 'Could not save the Soul. Your draft is preserved.',true);
    } finally {setBusy(false);}
  }
  function openSpecialist(id = '') {
    if (busy || !ownerContext()) return false;
    if (id && !rowFor(id)) return false;
    selected = id;
    if (detail) {detail.dataset.specialistId = ''; renderDetail();}
    if (document.getElementById('chatSettingsModal')?.hidden === false) window.VP3ChatSettings?.selectTab?.('specialists');
    else window.VP3ChatSettings?.open?.('specialists');
    if (id) {
      const draft = draftFor(rowFor(id));
      if (!draft.soul) void readSoul(id);
    }
    (id ? detail?.querySelector('[data-sm1-heading]') : catalog?.querySelector('.sm1-row-open'))?.focus();
    return true;
  }
  function install() {
    if (host) return;
    host = document.getElementById('chatSettingsSpecialistsPanel'); if (!host) return;
    host.classList.add('sm1-panel'); host.replaceChildren();
    notice = el('div','','sm1-notice'); notice.setAttribute('role','status'); notice.setAttribute('aria-live','polite');
    retry = button('Retry loading specialists',() => void refresh(),'sm1-retry'); retry.hidden = true;
    plan = el('div','','sm1-plan'); catalog = el('div','','sm1-catalog'); detail = el('div','','sm1-detail'); detail.hidden = true;
    const usageHost = el('section'); usageHost.hidden = true;
    usageView = window.VP3SpecialistUsage?.create(usageHost,{
      endpoint:cfg.usageEndpoint,ownerBinding:cfg.ownerBinding,subjectId:cfg.ownerId,
      isAllowed:() => ownerContext() && Boolean(state),
      onSummary:() => {for (const [id,row] of rows) row.usage.textContent = usageView?.rowLabel(id) || '';},
      onDenied:() => {
        accessDenied = true; state = null; epoch++; loading = false;
        window.VP3ChatSpecialists?.setRoster?.(null,cfg.ownerBinding);
        renderCatalog(); renderDetail(); feedback('Your account access changed. Reload before viewing specialist settings.',true);
      }
    });
    groups = {};
    for (const [kind,label] of [['base','Included specialists'],['extra','Extra specialists']]) {
      const section = el('section','','sm1-group'), list = el('div','','sm1-list');
      section.append(el('h3',label),list); catalog.append(section); groups[kind] = {section,list};
    }
    const training = el('a','Specialist Training');
    training.href = new URL('../specialist-training-dashboard.php',endpoint).href;
    host.append(training,plan,usageHost,notice,retry,catalog,detail);
    void refresh();
  }
  window.addEventListener('vp3:chat-settings-ready',install);
  window.addEventListener('vp3:chat-settings-tab',event => {
    if (event.detail?.tab === 'specialists' && (!state || Date.now() - loadedAt > 30000)) void refresh();
  });
  window.addEventListener('focus',() => {if (host && Date.now() - loadedAt > 30000) void refresh({quiet:true});});
  function watchRoster() {
    clearInterval(refreshTimer);
    refreshTimer = setInterval(() => {
      if (host && !document.hidden && ownerContext() && Date.now() - loadedAt >= 30000) void refresh({quiet:true});
    },30000);
  }
  window.addEventListener('pagehide',() => {clearInterval(refreshTimer); epoch++; loading = false;});
  window.addEventListener('pageshow',() => {watchRoster(); if (host && Date.now() - loadedAt > 30000) void refresh({quiet:true});});
  function contextChanged() {
    if (!host) return;
    epoch++; loading = false;
    renderCatalog(); renderDetail();
    if (!ownerContext()) feedback('Specialist settings are available in your own Agent chat.');
    else void refresh();
  }
  window.addEventListener('vp3:participant-selection-changed',contextChanged);
  window.addEventListener('vp3:participant-task-context',event => {participantActor = Number(event.detail?.participant_id) || 0; contextChanged();});
  window.VP3SpecialistManagement = Object.freeze({open:openSpecialist,refresh,
    snapshot:() => state && ownerContext() ? {state,ownerBinding:cfg.ownerBinding} : null,isBusy:() => busy});
  install();
  watchRoster();
})();
