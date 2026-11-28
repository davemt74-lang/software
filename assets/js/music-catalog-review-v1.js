/* Exact catalog reads and an explicitly confirmed, server-owned credit preview. */
(() => {
  'use strict';
  if (window.VP3MusicCatalogReviewV1) return;
  const protocol = 'vp3_music_catalog_review_v1', mounts = new WeakMap();
  const states = ['active','draft','published','archived','all'];
  const reviews = ['all','credits','identifiers','artwork','audio','duplicates','integrity'];
  const creditFields = ['writers','publishers','performers','label'];
  const fieldNames = {writers:'Writers',publishers:'Publishers',performers:'Performers',label:'Label'};
  const stateNames = {active:'Active songs',draft:'Drafts',published:'Published songs',archived:'Archived songs',all:'Active and archived'};
  const reviewNames = {all:'All review areas',credits:'Credits',identifiers:'Identifiers',artwork:'Artwork',audio:'Listening audio',duplicates:'Possible duplicates',integrity:'Catalog integrity'};
  const positive = value => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
  const count = value => Number.isSafeInteger(value) && value >= 0;
  const string = (value, max, empty = true) => typeof value === 'string' && (empty || value.trim() !== '')
    && Array.from(value).length <= max && !value.includes('\0');
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(value);
  const hex = (value, size) => typeof value === 'string' && new RegExp('^[a-f0-9]{' + size + '}$').test(value);
  // Native catalog DTO timestamps are Unix seconds; Chat projections use their
  // separate ISO contract. Keep units explicit for both display and expiry.
  const stamp = value => Number.isSafeInteger(value) && value > 0 && value <= 253402300799;
  const copy = value => JSON.parse(JSON.stringify(value));
  const ids = (value, max = 100) => Array.isArray(value) && value.length <= max && value.every(uuid) && new Set(value).size === value.length;
  const sameIds = (left, right) => ids(left, 200) && ids(right, 200) && JSON.stringify([...left].sort()) === JSON.stringify([...right].sort());
  const normalize = value => value.trim().replace(/\s+/gu, ' ');
  function filters(value) {
    if (!value || Array.isArray(value) || Object.keys(value).some(key => !['state','review','query','album_id','work_id','party_id'].includes(key))
      || !states.includes(value.state) || !reviews.includes(value.review) || !string(value.query,120)
      || !count(value.album_id) || value.album_id > 2147483647 || value.work_id !== '' && !uuid(value.work_id)
      || value.party_id !== '' && !uuid(value.party_id)) return null;
    return {state:value.state,review:value.review,query:normalize(value.query),album_id:value.album_id,work_id:value.work_id,party_id:value.party_id};
  }
  function pagination(value, length) {
    return value?.limit === 25 && value.returned === length && typeof value.has_more === 'boolean'
      && (value.has_more ? string(value.next_cursor,4096,false) : value.next_cursor === null);
  }
  function coverage(value) {
    return value?.candidate_limit === 1000 && count(value.checked_candidates) && value.checked_candidates <= 1000
      && count(value.window?.after_catalog_id) && (value.window.first_catalog_id === null || positive(value.window.first_catalog_id))
      && (value.window.last_catalog_id === null || positive(value.window.last_catalog_id))
      && (value.eligible_catalog_total === null || count(value.eligible_catalog_total))
      && (value.matching_total === null || count(value.matching_total)) && typeof value.scan_complete === 'boolean'
      && count(value.unavailable_candidates) && value.unavailable_candidates <= value.checked_candidates
      && ['workspace','unavailable'].includes(value.duplicate_check);
  }
  const node = (tag, value, className) => {
    const element = document.createElement(tag);
    if (value !== undefined && value !== null) element.textContent = String(value);
    if (className) element.className = className;
    return element;
  };
  function button(label, handler, data) {
    const element = node('button', label); element.type = 'button';
    if (data) element.setAttribute('data-' + data, '');
    element.addEventListener('click', handler); return element;
  }
  function labeled(caption, control) { const label = node('label'); label.append(node('span',caption),control); return label; }
  function input(name, max, type = 'text') { const element = node('input'); element.name = name; element.type = type; element.maxLength = max; return element; }
  function select(options, initial) {
    const element = node('select');
    for (const [value,label] of options) { const option = node('option',label); option.value = value; element.append(option); }
    element.value = initial; return element;
  }
  function announce(element, message, error = false) {
    element.replaceChildren(node('span',message)); element.dataset.state = error ? 'error' : 'ready'; element.hidden = !message;
  }
  function date(value) { return new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:'UTC'}).format(new Date(value * 1000)) + ' UTC'; }
  function mount(root) {
    if (mounts.has(root)) return mounts.get(root);
    const cfg = {owner:Number(root.dataset.owner),workspace:Number(root.dataset.workspace),csrf:root.dataset.csrf,
      endpoint:root.dataset.endpoint,reviewUrl:root.dataset.reviewUrl,name:root.dataset.workspaceName || 'Music Workspace'};
    let endpoint, reviewUrl, initial, initialPreview;
    try {
      endpoint = new URL(cfg.endpoint,location.href); reviewUrl = new URL(cfg.reviewUrl,location.href);
      initial = filters(JSON.parse(root.dataset.filters || 'null')); initialPreview = JSON.parse(root.dataset.preview || 'null');
    } catch (_) { return null; }
    if (!positive(cfg.owner) || !positive(cfg.workspace) || !string(cfg.csrf,500,false) || !initial
      || endpoint.origin !== location.origin || !endpoint.pathname.endsWith('/api/music-catalog-review-v1.php')
      || endpoint.username || endpoint.password || endpoint.search || endpoint.hash
      || reviewUrl.origin !== location.origin || reviewUrl.pathname !== endpoint.pathname.replace('/api/music-catalog-review-v1.php','/music-catalog-review.php')
      || reviewUrl.username || reviewUrl.password || reviewUrl.search || reviewUrl.hash
      || initialPreview !== null && (!hex(initialPreview?.id,32) || !hex(initialPreview?.hash,64))) return null;
    const base = endpoint.pathname.slice(0, -'/api/music-catalog-review-v1.php'.length);
    let epoch = 0, suspended = false, dead = false, authorized = false, listAttempt = 0, operation = 0, listBusy = false, mutationBusy = false;
    let selectedFilters = initial, page = null, currentCursor = null, back = [], selected = new Map();
    let preview = null, receipt = null, completionCurrent = null, previewRef = initialPreview, confirmed = '', pendingApply = null, expiryTimer = 0, failureConflicts = [];
    let source = null, replacement = null, targetKind = 'existing', draftFields = new Set();
    const requests = new Set(), pickers = new Set();
    const scoped = () => !dead && !suspended && root.isConnected && root.dataset.owner === String(cfg.owner)
      && root.dataset.workspace === String(cfg.workspace) && root.dataset.csrf === cfg.csrf
      && root.dataset.endpoint === cfg.endpoint && root.dataset.reviewUrl === cfg.reviewUrl;
    const locked = () => !authorized || mutationBusy || pendingApply !== null;
    function focus(element) {
      if (!scoped() || document.hidden) return;
      element.tabIndex = -1; element.focus({preventScroll:true});
      const scroller = root.closest('.mcr-scroll');
      if (!scroller) return;
      // A tall preview must scroll its content owner only. scrollIntoView can
      // also scroll an overflow-hidden shell in WebKit and displace the header.
      const viewport = scroller.getBoundingClientRect(), target = element.getBoundingClientRect();
      const top = viewport.top + 16, bottom = viewport.bottom - 16;
      const delta = target.top < top || target.height > bottom - top ? target.top - top
        : target.bottom > bottom ? target.bottom - bottom : 0;
      if (delta) scroller.scrollBy({top:delta,behavior:'instant'});
    }
    function withdraw(message) {
      epoch++; operation++; listAttempt++; dead = true; authorized = false;
      for (const controller of requests) controller.abort(); requests.clear(); clearTimeout(expiryTimer);
      selected.clear(); source = replacement = preview = receipt = completionCurrent = previewRef = pendingApply = null;
      confirmed = ''; draftFields.clear(); for (const picker of pickers) picker.clear();
      newName.value = newIpi.value = newPro.value = '';
      root.replaceChildren(node('h1','Catalog review is unavailable'),node('p',message,'mcr-notice'),button('Reload page',()=>location.reload()));
    }
    async function request(action, fields) {
      if (!scoped()) throw Object.assign(new Error('The review context changed.'),{stale:true});
      const mine = epoch, controller = new AbortController(); requests.add(controller);
      const timeout = setTimeout(()=>controller.abort(),30000);
      let response;
      try {
        response = await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
          headers:{'Content-Type':'application/json','Accept':'application/json'},
          body:JSON.stringify({protocol,csrf_token:cfg.csrf,workspace_id:cfg.workspace,action,...fields})});
        const data = await response.json();
        if (!scoped() || mine !== epoch) throw Object.assign(new Error('The review context changed.'),{stale:true});
        if (controller.signal.aborted) throw new Error('The response could not be confirmed.');
        if (!response.ok || data?.ok !== true) {
          const error = Object.assign(new Error(string(data?.error,1000,false) ? data.error : 'The catalog request could not be confirmed.'),
            {status:response.status,code:data?.code,conflicts:validConflicts(data?.conflicts) || []});
          if ([401,403,404,419].includes(response.status)) withdraw('Your account, workspace or source access changed. Reload before continuing.');
          throw error;
        }
        if (data.protocol !== protocol || data.owner_user_id !== cfg.owner || data.workspace?.id !== cfg.workspace || !string(data.workspace.name,190,false)) {
          withdraw('This response could not be matched to your current account and workspace.');
          throw Object.assign(new Error('The review scope changed.'),{stale:true});
        }
        return data;
      } catch (error) {
        if (!error.status && response && !response.ok) error.status = response.status;
        if (!dead && [401,403,404,419].includes(error.status)) withdraw('Your account, workspace or source access changed. Reload before continuing.');
        throw error;
      } finally { clearTimeout(timeout); requests.delete(controller); }
    }
    function safeUrl(value) {
      let url; try { url = new URL(value,location.href); } catch (_) { return null; }
      if (!string(value,3000,false) || value.includes('\\') || url.origin !== location.origin || url.username || url.password
        || url.searchParams.getAll('workspace').length !== 1 || url.searchParams.get('workspace') !== String(cfg.workspace)) return null;
      return url;
    }
    function action(value) {
      const url = safeUrl(value?.url), target = value?.target;
      if (!url || !string(value.label,120,false) || !target || !['catalog','album','work','party','workspace'].includes(target.kind)
        || (['work','party'].includes(target.kind) ? !uuid(target.id) : !positive(target.id))) return null;
      const expected = {workspace:String(cfg.workspace)};
      let path, hash = '';
      if (value.type === 'open_song' && target.kind === 'catalog') {
        path = '/music-library.php'; Object.assign(expected,{tab:'tracks',edit:String(target.id)}); hash = '#editor';
        if (url.searchParams.has('archived')) expected.archived = '1';
      } else if (value.type === 'open_album' && target.kind === 'album') {
        path = '/music-library.php'; Object.assign(expected,{tab:'albums',edit:String(target.id)}); hash = '#editor';
      } else if (value.type === 'repair_audio' && target.kind === 'catalog') {
        path = '/music-file-repair.php'; Object.assign(expected,{kind:'catalog',id:String(target.id)});
      } else if (['open_studio','import_project'].includes(value.type) && target.kind === 'catalog') {
        path = value.type === 'open_studio' ? '/music-studio.php' : '/music-project-import.php'; expected.track = String(target.id);
      } else if (value.type === 'open_review') {
        if (url.pathname !== reviewUrl.pathname || url.hash) return null;
        const allowed = ['workspace','state','review','query','album_id','work_id','party_id'];
        if ([...url.searchParams.keys()].some(key=>!allowed.includes(key) || url.searchParams.getAll(key).length !== 1)) return null;
        const selected = filters({state:url.searchParams.get('state') || 'active',review:url.searchParams.get('review') || 'all',query:url.searchParams.get('query') || '',
          album_id:Number(url.searchParams.get('album_id') || 0),work_id:url.searchParams.get('work_id') || '',party_id:url.searchParams.get('party_id') || ''});
        if (!selected || target.kind === 'work' && selected.work_id !== target.id || target.kind === 'party' && selected.party_id !== target.id
          || target.kind === 'album' && selected.album_id !== target.id || target.kind === 'workspace' && target.id !== cfg.workspace || target.kind === 'catalog') return null;
        return {type:value.type,label:value.label,url:url.href,target:copy(target)};
      } else return null;
      if (url.pathname !== base + path || url.hash !== hash || [...url.searchParams].length !== Object.keys(expected).length
        || Object.entries(expected).some(([key,item])=>url.searchParams.getAll(key).length !== 1 || url.searchParams.get(key) !== item)) return null;
      return {type:value.type,label:value.label,url:url.href,target:copy(target)};
    }
    function actions(values, max) {
      if (!Array.isArray(values) || values.length > max) return null;
      const result = values.map(action); return result.every(Boolean) ? result : null;
    }
    function finding(value) {
      const links = actions(value?.actions,3);
      if (!links || !string(value.code,80,false) || !reviews.slice(1).includes(value.category) || !['info','warning','blocked'].includes(value.severity)
        || value.field !== null && !string(value.field,80,false) || !string(value.message,400,false)
        || !Array.isArray(value.related) || value.related.length > 5 || value.related_total !== null && !count(value.related_total)) return null;
      if (value.related.some(item=>!['recording','work','album'].includes(item?.kind) || (item.kind === 'album' ? !positive(item.id) : !uuid(item.id))
        || !string(item.title,190) || item.catalog_track_id !== null && !positive(item.catalog_track_id) || item.archived !== null && typeof item.archived !== 'boolean')) return null;
      return {code:value.code,category:value.category,severity:value.severity,field:value.field,message:value.message,related:copy(value.related),related_total:value.related_total,actions:links};
    }
    function reviewRow(value) {
      const links = actions(value?.actions,8);
      if (!links || !positive(value.catalog_track_id) || value.source_track_id !== null && !positive(value.source_track_id)
        || value.recording_id !== null && !uuid(value.recording_id) || value.work_id !== null && !uuid(value.work_id)
        || !hex(value.catalog_revision,64) || !hex(value.revision_fingerprint,64)
        || value.metadata_revision !== null && !count(value.metadata_revision) || value.work_revision !== null && !count(value.work_revision)
        || !string(value.title,190) || !string(value.recording_version,190) || !value.album || value.album.id !== null && !positive(value.album.id)
        || !string(value.album.title,190) || typeof value.archived !== 'boolean' || typeof value.published !== 'boolean' || typeof value.selectable !== 'boolean'
        || !Array.isArray(value.selection_blockers) || value.selection_blockers.length > 30 || !value.selection_blockers.every(item=>string(item,80,false))
        || value.selectable && (!uuid(value.recording_id) || !uuid(value.work_id)) || !Array.isArray(value.findings) || value.findings.length > 40) return null;
      const findings = value.findings.map(finding); if (!findings.every(Boolean)) return null;
      for (const kind of ['isrc','iswc']) if (!['unknown','unassigned','provided','invalid'].includes(value.identifiers?.[kind]?.status) || !string(value.identifiers[kind].value,40)) return null;
      return {catalog_track_id:value.catalog_track_id,source_track_id:value.source_track_id,recording_id:value.recording_id,work_id:value.work_id,
        catalog_revision:value.catalog_revision,metadata_revision:value.metadata_revision,work_revision:value.work_revision,revision_fingerprint:value.revision_fingerprint,
        title:value.title,recording_version:value.recording_version,album:copy(value.album),archived:value.archived,published:value.published,
        selectable:value.selectable,selection_blockers:[...value.selection_blockers],identifiers:copy(value.identifiers),findings,actions:links};
    }
    function validConflicts(value) {
      const codes = ['catalog_revision','recording_revision','work_revision','mapping','work_membership','party_details','duplicate_credit'];
      if (!Array.isArray(value) || value.length > 200 || value.some(item=>!codes.includes(item?.code)
        || item.recording_id !== null && !uuid(item.recording_id) || item.work_id !== null && !uuid(item.work_id)
        || item.catalog_track_id !== null && !positive(item.catalog_track_id) || item.field !== null && !string(item.field,80,false)
        || ![item.expected,item.current].every(part=>part === null || count(part) || string(part,500)) || !string(item.message,1000,false))) return null;
      return copy(value);
    }
    function party(value, allowNew = false) {
      if (!value || !string(value.name,190,false) || !string(value.ipi ?? '',32) || !string(value.pro ?? '',120)) return null;
      if (allowNew && value.kind === 'new') return {kind:'new',name:value.name,ipi:value.ipi || '',pro:value.pro || ''};
      if (!uuid(value.party_id)) return null;
      return {party_id:value.party_id,name:value.name,ipi:value.ipi || '',pro:value.pro || ''};
    }
    function previewRecord(value) {
      if (!uuid(value?.recording_id) || !positive(value.catalog_track_id) || !string(value.title,190)
        || typeof value.selected !== 'boolean' || typeof value.affected !== 'boolean'
        || typeof value.archived !== 'boolean' || typeof value.published !== 'boolean'
        || value.work_id !== null && !uuid(value.work_id)) return null;
      return {recording_id:value.recording_id,catalog_track_id:value.catalog_track_id,work_id:value.work_id,title:value.title,
        recording_version:string(value.recording_version,190) ? value.recording_version : '',archived:value.archived,published:value.published,
        selected:value.selected,affected:value.affected};
    }
    function validPreview(value, expected, requestedChange = null) {
      if (!hex(value?.id,32) || !hex(value.hash,64) || value.actor_user_id !== cfg.owner || value.workspace?.id !== cfg.workspace
        || !stamp(value.created_at) || !stamp(value.expires_at) || !['ready','incomplete','blocked','stale','expired','applied'].includes(value.state)
        || typeof value.can_apply !== 'boolean' || value.can_apply && value.state !== 'ready'
        || !ids(value.selected_recording_ids) || !ids(value.affected_recording_ids) || !ids(value.additional_recording_ids)
        || !Array.isArray(value.records) || value.records.length > 200 || !Array.isArray(value.works) || value.works.length > 100
        || !Array.isArray(value.occurrences) || value.occurrences.length > 5000 || !Array.isArray(value.blocking_reasons)
        || value.blocking_reasons.length > 40 || !value.blocking_reasons.every(item=>string(item,80,false))
        || expected && (value.id !== expected.id || value.hash !== expected.hash)) return null;
      const records = value.records.map(previewRecord), conflicts = validConflicts(value.conflicts);
      if (!records.every(Boolean) || !conflicts || new Set(records.map(item=>item.catalog_track_id)).size !== records.length
        || !sameIds(records.map(item=>item.recording_id),[...new Set([...value.selected_recording_ids,...value.affected_recording_ids])])
        || !sameIds(records.filter(item=>item.selected).map(item=>item.recording_id),value.selected_recording_ids)
        || !sameIds(records.filter(item=>item.affected).map(item=>item.recording_id),value.affected_recording_ids)
        || !sameIds(value.additional_recording_ids,value.affected_recording_ids.filter(id=>!value.selected_recording_ids.includes(id)))) return null;
      const recordMap = new Map(records.map(item=>[item.recording_id,item]));
      if (new Set(value.works.map(work=>work?.work_id)).size !== value.works.length
        || value.works.some(work=>!uuid(work?.work_id) || !string(work.title,190) || !positive(work.revision) || !ids(work.recording_ids) || !work.recording_ids.length
          || work.recording_ids.some(id=>recordMap.get(id)?.work_id !== work.work_id || !recordMap.get(id)?.affected)
          || !Array.isArray(work.changed_fields) || !work.changed_fields.length || new Set(work.changed_fields).size !== work.changed_fields.length
          || !work.changed_fields.every(field=>['writers','publishers'].includes(field)))) return null;
      const workMap = new Map(value.works.map(work=>[work.work_id,work])), occurrences = [], occurrenceKeys = new Set();
      for (const item of value.occurrences) {
        const before = party(item?.before), after = party(item?.after,true);
        if (!before || !after || !['work','recording'].includes(item.owner?.kind) || !uuid(item.owner.id) || !creditFields.includes(item.field)
          || !string(item.role,100) || (item.field === 'label' ? item.position !== null || item.role !== '' : !count(item.position) || item.position > 49)
          || (['writers','publishers'].includes(item.field) ? item.owner.kind !== 'work' || !workMap.get(item.owner.id)?.changed_fields.includes(item.field)
            : item.owner.kind !== 'recording' || !recordMap.get(item.owner.id)?.affected)
          || item.before.role !== undefined && item.before.role !== item.role || item.after.role !== undefined && item.after.role !== item.role) return null;
        const key = item.owner.kind + ':' + item.owner.id + ':' + item.field + ':' + item.position;
        if (occurrenceKeys.has(key)) return null;
        occurrenceKeys.add(key);
        if (requestedChange && (before.party_id !== requestedChange.from_party_id || !requestedChange.fields.includes(item.field)
          || (requestedChange.replacement.kind === 'existing' ? after.party_id !== requestedChange.replacement.party_id
            : after.kind !== 'new' || ['name','ipi','pro'].some(field=>after[field] !== requestedChange.replacement[field])))) return null;
        occurrences.push({owner:copy(item.owner),field:item.field,position:item.position,role:item.role,before,after});
      }
      const explained = new Set(value.works.flatMap(work=>work.recording_ids));
      for (const item of occurrences) if (item.owner.kind === 'recording') explained.add(item.owner.id);
      if (!sameIds([...explained],value.affected_recording_ids)
        || value.works.some(work=>work.changed_fields.some(field=>!occurrences.some(item=>item.owner.kind === 'work' && item.owner.id === work.work_id && item.field === field)))) return null;
      if (value.can_apply && (value.additional_recording_ids.length || value.blocking_reasons.length || conflicts.length || !occurrences.length || !value.affected_recording_ids.length)) return null;
      return {id:value.id,hash:value.hash,created_at:value.created_at,expires_at:value.expires_at,state:value.state,can_apply:value.can_apply,
        selected_recording_ids:[...value.selected_recording_ids],affected_recording_ids:[...value.affected_recording_ids],additional_recording_ids:[...value.additional_recording_ids],
        records,works:copy(value.works),occurrences,blocking_reasons:[...value.blocking_reasons],conflicts};
    }
    function validReceipt(value, expected) {
      if (!uuid(value?.request_id) || value.preview_id !== expected.id || value.preview_hash !== expected.hash || !stamp(value.applied_at)
        || !uuid(value.replacement_party_id) || !Array.isArray(value.works) || value.works.length > 100 || !Array.isArray(value.recordings) || value.recordings.length > 100
        || value.works.some(item=>!uuid(item.work_id) || !positive(item.before_revision) || item.after_revision !== item.before_revision + 1)
        || value.recordings.some(item=>!uuid(item.recording_id) || !positive(item.catalog_track_id) || !positive(item.before_revision) || item.after_revision !== item.before_revision + 1)
        || !ids(value.recordings.map(item=>item.recording_id))) return null;
      return copy(value);
    }
    function editorLink(row, caption) {
      const link = node('a',caption || row.title || 'Untitled song');
      link.href = base + '/music-library.php?workspace=' + cfg.workspace + '&tab=tracks&edit=' + row.catalog_track_id + (row.archived ? '&archived=1' : '') + '#editor';
      return link;
    }
    function actionLinks(values) {
      const host = node('div',null,'mcr-actions');
      for (const item of values) { const link = node('a',item.label); link.href = item.url; host.append(link); }
      return host;
    }
    function identity(value, showCreditDetails = true) {
      const host = node('div',null,'mcr-identity');
      host.append(node('strong',value?.name || 'No contributor selected'));
      if (showCreditDetails) host.append(node('small','IPI / CAE: ' + (value?.ipi || 'Not entered') + ' · PRO / collecting society: ' + (value?.pro || 'Not entered')));
      if (value?.party_id) { const detail = node('details'); detail.append(node('summary','Contributor identity'),node('code',value.party_id)); host.append(detail); }
      else if (value?.kind === 'new') host.append(node('small','New contributor; created only when this reviewed change is applied.'));
      return host;
    }

    // Native controls use explicit selection; changing a search never selects its results.
    root.replaceChildren();
    const heading = node('header',null,'mcr-heading');
    heading.append(node('p',cfg.name,'mcr-kicker'),node('h1','Catalog review'),node('p','Find song details to review, open the exact editor, and preview contributor corrections across selected recordings.'));
    const form = node('form',null,'mcr-filters'), query = input('query',120,'search'); query.value = initial.query; query.dataset.reviewSearch = '';
    const state = select(states.map(value=>[value,stateNames[value]]),initial.state); state.dataset.reviewState = '';
    const review = select(reviews.map(value=>[value,reviewNames[value]]),initial.review); review.dataset.reviewFilter = '';
    const filterActions = node('div',null,'mcr-actions'), search = button('Search catalog',()=>void searchCatalog()), reset = button('Clear filters',()=>{
      query.value = ''; state.value = 'active'; review.value = 'all'; selectedFilters = filters({state:'active',review:'all',query:'',album_id:0,work_id:'',party_id:''});
      for (const picker of filterPickers) picker.set(null); void searchCatalog();
    });
    filterActions.append(search,reset); form.append(labeled('Search titles, versions or identifiers',query),labeled('Song state',state),labeled('Review area',review));
    const entityFilters = node('details',null,'mcr-entity-filters'); entityFilters.append(node('summary','Filter by album, composition or contributor'));
    const listStatus = node('div',null,'mcr-status'); listStatus.setAttribute('role','status'); listStatus.setAttribute('aria-live','polite');
    const coverageHost = node('p',null,'mcr-coverage'); coverageHost.dataset.reviewCoverage = '';
    const results = node('div',null,'mcr-results'); results.dataset.reviewResults = '';
    const paginationHost = node('nav',null,'mcr-pagination'); paginationHost.setAttribute('aria-label','Catalog review pages');
    const previous = button('Previous',()=>{if (!back.length || listBusy) return; currentCursor = back.pop(); void loadList(true);},'review-previous');
    const next = button('Continue review',()=>{if (!page?.pagination.has_more || listBusy) return; back.push(currentCursor); currentCursor = page.pagination.next_cursor; void loadList(true);},'review-next');
    const pageLabel = node('span'); paginationHost.append(previous,pageLabel,next);
    const selectionHost = node('section',null,'mcr-selection'); selectionHost.dataset.reviewSelection = '';
    const selectionTitle = node('h2','Selected recordings'), selectionStatus = node('p'); selectionStatus.setAttribute('role','status');
    const selectionDetails = node('details'), selectionSummary = node('summary','Review selection'), selectionList = node('ul',null,'mcr-selected-list');
    selectionDetails.append(selectionSummary,selectionList);
    const selectPage = button('Select this page',()=>changeSelection((page?.items || []).filter(item=>item.selectable),true));
    const clearSelection = button('Clear selection',()=>{if (locked()) return; selected.clear(); invalidatePreview(); renderSelection(); renderResults(); sync();});
    const selectionActions = node('div',null,'mcr-actions'); selectionActions.append(selectPage,clearSelection);
    selectionHost.append(selectionTitle,selectionStatus,selectionActions,selectionDetails);
    const batch = node('section',null,'mcr-batch'); batch.append(node('h2','Replace a contributor'),node('p','Choose the exact saved contributor and the fields to change. Existing credit roles and ordering are preserved.'));
    const draft = node('fieldset',null,'mcr-draft'), sourceHost = node('div',null,'mcr-source'); sourceHost.dataset.creditSource = '';
    const fieldset = node('fieldset',null,'mcr-field-selection'), fieldOptions = node('div'); fieldset.append(node('legend','Where to replace it'),fieldOptions);
    const fieldControls = [];
    for (const field of creditFields) { const control = input('credit_field',50,'checkbox'); control.value = field; control.dataset.creditField = field;
      const label = node('label',null,'mcr-checkbox'); label.append(control,node('span',fieldNames[field])); fieldOptions.append(label); fieldControls.push(control);
      control.addEventListener('change',()=>{if (locked()) return; control.checked ? draftFields.add(field) : draftFields.delete(field); invalidatePreview(); sync();}); }
    const targetHost = node('div',null,'mcr-replacement'); targetHost.dataset.creditReplacement = '';
    const targetType = select([['existing','Choose an existing contributor'],['new','Enter corrected contributor details']],'existing'); targetHost.append(labeled('Replacement',targetType));
    const newTarget = node('div',null,'mcr-new-target'), newName = input('replacement_name',190), newIpi = input('replacement_ipi',32), newPro = input('replacement_pro',120);
    newTarget.append(labeled('Contributor name',newName),labeled('IPI / CAE, if known',newIpi),labeled('PRO / collecting society, if known',newPro)); newTarget.hidden = true;
    const targetPickerHost = node('div'); targetHost.append(targetPickerHost,newTarget);
    draft.append(sourceHost,fieldset,targetHost); batch.append(draft);
    const previewButton = button('Preview change',()=>void createPreview(),'credit-preview');
    const operationStatus = node('div',null,'mcr-status'); operationStatus.setAttribute('role','status'); operationStatus.setAttribute('aria-live','polite');
    const recovery = node('div',null,'mcr-actions'), previewHost = node('div',null,'mcr-plan'); previewHost.dataset.creditPreviewResult = '';
    batch.append(previewButton,operationStatus,recovery,previewHost);
    root.append(heading,form,listStatus,coverageHost,results,paginationHost,selectionHost,batch);

    function makePicker(host, entity, caption, onChoose, selector) {
      let sequence = 0, chosen = null, resultPage = null, requestedCursor = null;
      const wrap = node('div',null,'mcr-lookup'), detail = node('details'), summary = node('summary',caption), chosenHost = node('div');
      const searchHost = node('div',null,'mcr-lookup-search'), field = input('lookup_' + entity,120,'search');
      if (selector) field.setAttribute('data-' + selector,'');
      const statusHost = node('p',null,'mcr-muted'); statusHost.setAttribute('role','status');
      const choices = node('div',null,'mcr-lookup-results'), searchButton = button('Search ' + (entity === 'party' ? 'contributors' : entity === 'work' ? 'compositions' : 'albums'),()=>void load(null));
      const more = button('More results',()=>{if (resultPage?.has_more) void load(resultPage.next_cursor);}); more.hidden = true;
      const clear = button('Clear choice',()=>{if (locked()) return; set(null); onChoose(null);});
      searchHost.append(labeled('Search ' + caption.toLowerCase(),field),searchButton); detail.append(summary,searchHost,statusHost,choices,more); wrap.append(chosenHost,detail,clear); host.append(wrap);
      const idOf = item => item?.[entity === 'party' ? 'party_id' : entity === 'work' ? 'work_id' : 'album_id'];
      function valid(item) {
        if (entity === 'party') return party(item);
        if (entity === 'work') return uuid(item?.work_id) && string(item.title,190) && positive(item.revision) && string(item.iswc,40)
          && ['unknown','unassigned','provided','invalid'].includes(item.iswc_status) ? copy(item) : null;
        return positive(item?.album_id) && string(item.title,190) && hex(item.catalog_revision,64) ? copy(item) : null;
      }
      function paint() {
        chosenHost.replaceChildren();
        if (chosen) chosenHost.append(entity === 'party' ? identity(chosen) : node('p',chosen.title || 'Untitled ' + entity,'mcr-identity'));
        else chosenHost.append(node('p','No ' + (entity === 'party' ? 'contributor' : entity === 'work' ? 'composition' : 'album') + ' selected.','mcr-muted'));
        clear.hidden = !chosen;
      }
      function set(item) { chosen = item ? copy(item) : null; paint(); }
      async function load(cursor, selectedId) {
        if (!scoped() || !authorized) return;
        const mine = ++sequence, wanted = normalize(field.value), exact = selectedId ?? idOf(chosen);
        if (!string(wanted,120)) { announce(statusHost,'Search is limited to 120 characters.',true); return; }
        choices.replaceChildren(); resultPage = null; more.hidden = true; searchButton.disabled = true; requestedCursor = cursor;
        announce(statusHost,'Checking current ' + (entity === 'party' ? 'contributors' : entity === 'work' ? 'compositions' : 'albums') + '…');
        try {
          const data = await request('lookup',{entity,query:wanted,cursor,selected_ids:exact ? [exact] : []});
          if (mine !== sequence || !scoped()) return;
          if (data.entity !== entity || data.query !== wanted || !Array.isArray(data.items) || data.items.length > 25 || !Array.isArray(data.selected)
            || data.selected.length !== (exact ? 1 : 0) || !pagination(data.pagination,data.items.length)) throw new Error('The lookup could not be verified.');
          const items = data.items.map(valid), selectedItems = data.selected.map(valid);
          if (!items.every(Boolean) || !selectedItems.every(Boolean) || exact && idOf(selectedItems[0]) !== exact) throw new Error('The chosen identity could not be verified.');
          if (exact) set(selectedItems[0]);
          resultPage = data.pagination;
          for (const item of items) {
            const choose = input('choice_' + entity + '_' + caption,0,'radio'); choose.value = String(idOf(item)); choose.checked = idOf(chosen) === idOf(item);
            const label = node('label',null,'mcr-choice'), text = node('span'); text.append(node('strong',entity === 'party' ? item.name : item.title || 'Untitled ' + entity));
            if (entity === 'party') text.append(node('small','IPI / CAE: ' + (item.ipi || 'Not entered') + ' · PRO: ' + (item.pro || 'Not entered')),node('small','Identity ' + item.party_id));
            label.append(choose,text); choices.append(label);
            choose.addEventListener('change',()=>{if (locked()) return; set(item); onChoose(copy(item)); detail.open = false;});
          }
          more.hidden = !resultPage.has_more; announce(statusHost,items.length ? items.length + ' results shown.' : 'No matching results in this page.');
        } catch (error) { if (!error.stale && !dead && mine === sequence) announce(statusHost,error.message,true); }
        finally { if (scoped() && mine === sequence) searchButton.disabled = false; }
      }
      field.addEventListener('keydown',event=>{if (event.key === 'Enter') {event.preventDefault(); void load(null);}});
      const picker = {set,load,get:()=>chosen,clear:()=>{sequence++; chosen = null; resultPage = null; field.value = ''; choices.replaceChildren(); chosenHost.replaceChildren();},
        lock:()=>{const disabled = locked(); searchButton.disabled = disabled; field.disabled = disabled; clear.disabled = disabled; more.disabled = disabled; choices.querySelectorAll('input').forEach(item=>{item.disabled = disabled;});}};
      pickers.add(picker); paint(); return picker;
    }
    const filterPickers = [];
    for (const [entity,key,label] of [['album','album_id','Album'],['work','work_id','Composition'],['party','party_id','Contributor']]) {
      const host = node('div'); entityFilters.append(host);
      const picker = makePicker(host,entity,label,item=>{selectedFilters[key] = item ? item[entity === 'party' ? 'party_id' : entity === 'work' ? 'work_id' : 'album_id'] : entity === 'album' ? 0 : ''; void searchCatalog();});
      picker.filterKey = key; filterPickers.push(picker);
    }
    form.append(entityFilters,filterActions);
    const sourcePicker = makePicker(sourceHost,'party','Contributor to replace',item=>{source = item; invalidatePreview(); sync();},'credit-source-search');
    const targetPicker = makePicker(targetPickerHost,'party','Replacement contributor',item=>{replacement = item; invalidatePreview(); sync();},'credit-target-search');

    function invalidatePreview() {
      if (pendingApply) return;
      operation++; clearTimeout(expiryTimer); preview = receipt = completionCurrent = previewRef = null; confirmed = ''; failureConflicts = [];
      previewHost.replaceChildren(); recovery.replaceChildren(); announce(operationStatus,''); updateLocation();
    }
    function sync() {
      draft.disabled = locked(); previewButton.disabled = locked() || !selected.size || !source || !draftFields.size
        || (targetKind === 'existing' ? !replacement || replacement.party_id === source.party_id : !normalize(newName.value));
      selectPage.disabled = locked() || !page?.items.some(item=>item.selectable); clearSelection.disabled = locked() || !selected.size;
      previous.disabled = !authorized || listBusy || !back.length; next.disabled = !authorized || listBusy || !page?.pagination.has_more;
      search.disabled = listBusy; reset.disabled = listBusy;
      results.querySelectorAll('[data-recording-select]').forEach(control=>{control.checked = selected.has(control.value); control.disabled = locked();});
      selectionList.querySelectorAll('button').forEach(control=>{control.disabled = locked();});
      for (const picker of pickers) picker.lock();
    }
    function changeSelection(rows, add) {
      if (locked()) return;
      const nextSelection = new Map(selected);
      for (const row of rows) if (uuid(row.recording_id)) add ? nextSelection.set(row.recording_id,copy(row)) : nextSelection.delete(row.recording_id);
      if (nextSelection.size > 100) { announce(selectionStatus,'Choose at most 100 recordings. Your previous selection is kept.',true); sync(); return; }
      selected = nextSelection; invalidatePreview(); renderSelection(); sync();
    }
    function renderSelection() {
      const onPage = (page?.items || []).filter(item=>selected.has(item.recording_id)).length;
      announce(selectionStatus,selected.size + ' recordings selected · ' + onPage + ' on this page.');
      selectionSummary.textContent = 'Review all ' + selected.size + ' selected recordings'; selectionList.replaceChildren();
      for (const row of selected.values()) {
        const item = node('li'), body = node('div'); body.append(editorLink(row),node('small',row.archived ? 'Archived' : row.published ? 'Published' : 'Draft'));
        const remove = button('Remove',()=>changeSelection([row],false)); remove.setAttribute('aria-label','Remove ' + (row.title || 'untitled song') + ' from selection');
        item.append(body,remove); selectionList.append(item);
      }
    }
    function renderResults() {
      results.replaceChildren();
      if (!page) return;
      if (!page.items.length) results.append(node('p',page.pagination.has_more
        ? 'No matching findings in this checked group. Continue review to check more songs.'
        : page.coverage.unavailable_candidates ? 'Some catalog details could not be checked. Refresh this review when they are available.'
          : 'No matches in the checked catalog group for these filters.','mcr-empty'));
      for (const row of page.items) {
        const article = node('article',null,'mcr-row'), head = node('div',null,'mcr-row-heading'), title = node('div');
        title.append(node('h3',row.title || 'Untitled song'),node('p',[row.recording_version,row.album.title || 'Single / unassigned album'].filter(Boolean).join(' · '),'mcr-muted'));
        const badges = node('div',null,'mcr-badges'); badges.append(node('span',row.archived ? 'Archived' : row.published ? 'Published' : 'Draft','mcr-badge'));
        for (const kind of ['isrc','iswc']) { const id = row.identifiers[kind]; badges.append(node('span',kind.toUpperCase() + ': ' + (id.status === 'provided' ? id.value : id.status === 'invalid' ? 'Needs format review' : id.status),'mcr-badge')); }
        title.append(badges);
        if (row.selectable) {
          const control = input('recording',0,'checkbox'); control.value = row.recording_id; control.dataset.recordingSelect = row.recording_id; control.checked = selected.has(row.recording_id);
          const label = node('label',null,'mcr-checkbox'); label.append(control,node('span','Select ' + (row.title || 'untitled song') + (row.recording_version ? ' · ' + row.recording_version : ''),'mcr-sr-only'));
          control.addEventListener('change',()=>changeSelection([row],control.checked)); head.append(label);
        }
        head.append(title); article.append(head);
        if (!row.selectable) article.append(node('p','This recording cannot be selected until its catalog identity or metadata is available.','mcr-muted'));
        const findings = node('ul',null,'mcr-findings');
        for (const item of row.findings) {
          const li = node('li'); li.append(node('p',item.message));
          if (item.related.length) li.append(node('p','Related: ' + item.related.map(related=>(related.title || 'Untitled item') + (related.archived ? ' (archived)' : '')).join('; ')
            + (item.related_total !== null && item.related_total > item.related.length ? ' · ' + item.related_total + ' in total' : ''),'mcr-muted'));
          if (item.actions.length) li.append(actionLinks(item.actions)); findings.append(li);
        }
        if (row.findings.length) article.append(findings); else article.append(node('p','No findings in the checks completed for this song.','mcr-muted'));
        if (row.actions.length) article.append(actionLinks(row.actions)); results.append(article);
      }
      const value = page.coverage;
      coverageHost.textContent = 'Checked ' + value.checked_candidates + ' candidate songs in this window · ' + page.items.length + ' results shown'
        + (value.eligible_catalog_total === null ? '' : ' · ' + value.eligible_catalog_total + ' candidates match the workspace, state, album and composition scope before text, contributor and review filters')
        + '. ' + (value.scan_complete ? 'No more candidates remained after this window.' : 'More candidates remain.')
        + (value.unavailable_candidates ? ' ' + value.unavailable_candidates + ' candidates could not be fully checked.' : '')
        + (value.duplicate_check === 'unavailable' ? ' Duplicate checks are unavailable.' : ' Duplicate checks use this workspace, including archived recordings.')
        + ' Checked ' + date(page.checked_at) + '.';
      pageLabel.textContent = value.matching_total === null ? 'Matching total is not established.' : value.matching_total + ' matching results at this check.';
      next.textContent = page.items.length ? 'Next results' : 'Continue review'; renderSelection(); sync();
    }
    function updateLocation() {
      if (!scoped()) return;
      const url = new URL(reviewUrl);
      url.searchParams.set('workspace',String(cfg.workspace));
      for (const [key,value] of Object.entries(selectedFilters)) if (value !== '' && value !== 0 && !(key === 'state' && value === 'active') && !(key === 'review' && value === 'all')) url.searchParams.set(key,String(value));
      if (previewRef) {url.searchParams.set('preview_id',previewRef.id); url.searchParams.set('preview_hash',previewRef.hash);}
      history.replaceState(null,'',url.href);
    }
    async function searchCatalog() {
      const nextFilters = filters({...selectedFilters,query:query.value,state:state.value,review:review.value});
      if (!nextFilters) {announce(listStatus,'Use valid filters and a search of up to 120 characters.',true); return;}
      selectedFilters = nextFilters; query.value = nextFilters.query; currentCursor = null; back = [];
      await loadList();
    }
    async function loadList(moveFocus = false) {
      if (!scoped()) return;
      const mine = ++listAttempt, requested = copy(selectedFilters), cursor = currentCursor;
      listBusy = true; page = null; results.replaceChildren(); coverageHost.textContent = ''; pageLabel.textContent = ''; announce(listStatus,'Checking the current workspace catalog…'); sync();
      try {
        const data = await request('list',{filters:requested,cursor});
        if (mine !== listAttempt || !scoped()) return;
        const normalized = filters(data.filters);
        if (!normalized || JSON.stringify(normalized) !== JSON.stringify(requested) || !stamp(data.checked_at) || !Array.isArray(data.items) || data.items.length > 25
          || !pagination(data.pagination,data.items.length) || !coverage(data.coverage) || data.coverage.checked_candidates < data.items.length
          || data.coverage.scan_complete === data.pagination.has_more) throw new Error('The catalog page could not be verified.');
        const items = data.items.map(reviewRow);
        if (!items.every(Boolean) || new Set(items.map(item=>item.catalog_track_id)).size !== items.length) throw new Error('The catalog rows could not be verified.');
        authorized = true; page = {items,checked_at:data.checked_at,pagination:copy(data.pagination),coverage:copy(data.coverage)};
        updateLocation(); renderResults(); announce(listStatus,''); if (moveFocus) focus(results);
      } catch (error) {
        if (error.stale || dead || mine !== listAttempt) return;
        announce(listStatus,error.message,true); listStatus.append(button('Retry catalog',()=>void loadList()));
      } finally { if (scoped() && mine === listAttempt) {listBusy = false; sync();} }
    }

    // Preview/apply below use no client patch and never rewrite the reviewed baseline.
    function currentChange() {
      if (!source || !selected.size || !draftFields.size) return null;
      const target = targetKind === 'existing' ? replacement && {kind:'existing',party_id:replacement.party_id}
        : {kind:'new',name:normalize(newName.value),ipi:normalize(newIpi.value),pro:normalize(newPro.value)};
      if (!target || target.kind === 'new' && (!string(target.name,190,false) || !string(target.ipi,32) || !string(target.pro,120))) return null;
      return {operation:'replace_party',from_party_id:source.party_id,fields:creditFields.filter(field=>draftFields.has(field)),replacement:target};
    }
    function renderConflicts(values) {
      const host = node('section',null,'mcr-conflicts'); host.dataset.creditConflicts = ''; host.append(node('h3','Changes since the preview'));
      const list = node('ul');
      for (const item of values) {const li = node('li'); li.append(node('p',item.message),node('small',
        (item.field ? 'Field: ' + (fieldNames[item.field] || item.field) + '. ' : '') + (item.expected === null ? '' : 'Reviewed version: ' + item.expected + '. ')
        + (item.current === null ? '' : 'Current version: ' + item.current + '.'))); list.append(li);}
      host.append(list,node('p','No changes from this request were applied. Check the current details and create a new preview.')); return host;
    }
    function renderRecovery() {
      recovery.replaceChildren();
      if (pendingApply) {
        const retry = button('Retry the same apply request',()=>void applyPending(),'credit-retry'); retry.disabled = mutationBusy;
        const check = button('Check saved result',()=>void readPreview()); check.disabled = mutationBusy; recovery.append(retry,check);
      } else if (previewRef && (!preview && !receipt || preview?.state === 'applied' && !receipt)) {
        const check = button('Check saved result',()=>void readPreview(),'credit-retry'); check.disabled = mutationBusy; recovery.append(check);
      }
    }
    function renderPreview() {
      previewHost.replaceChildren(); clearTimeout(expiryTimer); renderRecovery();
      if (receipt) {
        const host = node('section'); host.dataset.creditReceipt = ''; host.append(node('h2','Contributor change applied'),
          node('p',receipt.recordings.length + ' recordings and ' + receipt.works.length + ' shared compositions changed.'),node('p','Applied ' + date(receipt.applied_at) + '.','mcr-muted'));
        if (completionCurrent?.changed_since_apply) host.append(node('p','Some current details changed after that application. This receipt confirms the earlier change; open the current song details to review later edits.','mcr-notice'));
        const list = node('ul',null,'mcr-plan-songs');
        for (const item of receipt.recordings) {const row = preview?.records.find(row=>row.recording_id === item.recording_id) || {catalog_track_id:item.catalog_track_id,title:'Recording ' + item.catalog_track_id}; const li = node('li'); li.append(editorLink(row),node('span','Metadata revision ' + item.before_revision + ' → ' + item.after_revision)); list.append(li);}
        host.append(list,button('Start another review',()=>{if (mutationBusy) return; selected.clear(); source = replacement = null; sourcePicker.set(null); targetPicker.set(null); draftFields.clear(); fieldControls.forEach(item=>{item.checked = false;}); newName.value = newIpi.value = newPro.value = ''; invalidatePreview(); renderSelection(); sync(); focus(selectionHost);}));
        previewHost.append(host); return;
      }
      if (!preview) {if (failureConflicts.length) previewHost.append(renderConflicts(failureConflicts)); return;}
      previewHost.dataset.previewState = preview.state;
      previewHost.append(node('h2','Review the proposed change'),node('p','Preview expires ' + date(preview.expires_at) + '.','mcr-muted'));
      const impacted = preview.records.filter(item=>item.affected), archived = impacted.filter(item=>item.archived).length;
      const impact = node('div',null,'mcr-impact');
      for (const [countValue,label] of [[preview.selected_recording_ids.length,'selected'],[impacted.length,'recordings affected'],[preview.works.length,'compositions affected'],[archived,'archived recordings affected']]) {
        const item = node('p'); item.append(node('strong',countValue),document.createTextNode(' ' + label)); impact.append(item);
      }
      previewHost.append(impact);
      const unchanged = preview.records.filter(item=>item.selected && !item.affected);
      if (unchanged.length) previewHost.append(node('p',unchanged.length + ' selected recordings contain no matching credit and will remain unchanged.','mcr-muted'));
      for (const work of preview.works) {
        const section = node('details',null,'mcr-work'); section.open = true;
        section.append(node('summary','Shared composition: ' + (work.title || 'Untitled composition')),node('p','Writer and publisher credits belong to this composition. Every linked recording must be selected.','mcr-muted'));
        const list = node('ul',null,'mcr-plan-songs');
        for (const id of work.recording_ids) {const row = preview.records.find(item=>item.recording_id === id); if (!row) continue; const item = node('li'); item.append(editorLink(row),node('span',(row.archived ? 'Archived · ' : row.published ? 'Published · ' : 'Draft · ') + (row.selected ? 'Selected' : 'Additional selection required'))); list.append(item);}
        section.append(list); previewHost.append(section);
      }
      const table = node('table',null,'mcr-change-table'); table.append(node('caption','Only these credit occurrences change. Roles, list positions and other credits stay the same.'));
      const thead = node('thead'), headings = node('tr'); for (const label of ['Credit','Before','After']) headings.append(node('th',label)); thead.append(headings); table.append(thead);
      const tbody = node('tbody');
      for (const item of preview.occurrences) {
        const tr = node('tr'), field = node('td'), before = node('td'), after = node('td'); field.dataset.label = 'Credit'; before.dataset.label = 'Before'; after.dataset.label = 'After';
        const owner = item.owner.kind === 'work' ? preview.works.find(value=>value.work_id === item.owner.id) : preview.records.find(value=>value.recording_id === item.owner.id);
        field.append(node('strong',fieldNames[item.field] + (item.position === null ? '' : ' · position ' + (item.position + 1))),node('small',owner?.title || (item.owner.kind === 'work' ? 'Shared composition' : 'Recording')));
        if (item.field !== 'label') field.append(node('small','Role: ' + (item.role || 'Not entered')));
        before.append(identity(item.before,item.field !== 'label')); after.append(identity(item.after,item.field !== 'label')); tr.append(field,before,after); tbody.append(tr);
      }
      table.append(tbody); if (preview.occurrences.length) previewHost.append(table);
      if (preview.additional_recording_ids.length) {
        const additional = node('section'); additional.dataset.creditAdditional = ''; additional.append(node('h3','Additional recordings required'),node('p','Select these exact recordings, then create a new preview.'));
        for (const id of preview.additional_recording_ids) {
          const row = preview.records.find(item=>item.recording_id === id), control = input('additional_recording',0,'checkbox'); control.value = id; control.dataset.additionalRecording = id; control.disabled = locked();
          const label = node('label',null,'mcr-checkbox'); label.append(control,node('span',(row?.title || 'Untitled song') + (row?.archived ? ' · Archived' : ''))); additional.append(label);
        }
        const add = button('Add the checked recordings',()=>{
          if (locked()) return;
          const checked = [...additional.querySelectorAll('input')].filter(item=>item.checked).map(item=>item.value), rows = preview.records.filter(item=>checked.includes(item.recording_id));
          if (!rows.length) {announce(operationStatus,'Choose the additional recordings to include, then create a new preview.'); return;}
          changeSelection(rows,true); announce(operationStatus,'Selection updated. Create a new preview to review its complete impact.'); focus(previewButton);
        }); add.disabled = locked(); additional.append(add); previewHost.append(additional);
      }
      const blockerNames = {no_matches:'No selected credit matches this exact contributor.',selection_incomplete:'The complete shared-work impact is not selected.',duplicate_credit:'The replacement would repeat the same contributor and role.',mapping_conflict:'A catalog or Player relationship needs review.',recording_unavailable:'A recording is unavailable.',work_unavailable:'A composition is unavailable.',metadata_unavailable:'Metadata is unavailable.',party_details_conflict:'Saved contributor details changed.',preview_stale:'The catalog changed after this preview.',preview_expired:'This preview expired.',preview_applied:'This preview was already applied.'};
      if (preview.blocking_reasons.length || preview.state !== 'ready') {
        const notice = node('section',null,'mcr-notice'); notice.append(node('h3','Resolve before applying'));
        const list = node('ul'); for (const reason of preview.blocking_reasons) list.append(node('li',blockerNames[reason] || 'This preview cannot currently be applied.'));
        if (!preview.blocking_reasons.length) list.append(node('li',preview.state === 'expired' ? 'This preview expired.' : preview.state === 'applied' ? 'This preview has already been applied.' : 'This preview is no longer current.'));
        notice.append(list); previewHost.append(notice);
      }
      if (preview.conflicts.length) previewHost.append(renderConflicts(preview.conflicts));
      if (preview.can_apply && preview.state === 'ready' && !pendingApply) {
        const expired = preview.expires_at * 1000 <= Date.now(), confirmation = node('div',null,'mcr-confirmation');
        confirmation.append(node('p','Replace this contributor in ' + impacted.length + ' recordings and ' + preview.works.length + ' compositions. ' + archived + ' affected recordings are archived.'));
        const control = input('confirm_review',0,'checkbox'); control.dataset.creditConfirm = ''; control.checked = confirmed === preview.id + ':' + preview.hash; control.disabled = mutationBusy || expired;
        const label = node('label',null,'mcr-checkbox'); label.append(control,node('span','I reviewed the recordings and credit changes above.'));
        const apply = button('Apply reviewed change',()=>{
          if (!scoped() || !preview?.can_apply || confirmed !== preview.id + ':' + preview.hash || preview.expires_at * 1000 <= Date.now() || locked()) return;
          const id = globalThis.crypto?.randomUUID?.(); if (!uuid(id)) {announce(operationStatus,'A secure request could not be created. Reload and try again.',true); return;}
          pendingApply = {request_id:id,preview_id:preview.id,preview_hash:preview.hash,selected_recording_ids:[...preview.selected_recording_ids].sort()}; confirmed = ''; void applyPending();
        },'credit-apply'); apply.disabled = !control.checked || mutationBusy || expired;
        control.addEventListener('change',()=>{confirmed = control.checked ? preview.id + ':' + preview.hash : ''; apply.disabled = !control.checked || mutationBusy || preview.expires_at * 1000 <= Date.now();});
        confirmation.append(label,apply); if (expired) confirmation.append(node('p','This preview expired. Create a new preview before applying.','mcr-notice'));
        else expiryTimer = setTimeout(()=>{confirmed = ''; if (scoped()) renderPreview();},Math.min(2147483647,Math.max(1,preview.expires_at * 1000 - Date.now() + 10)));
        previewHost.append(confirmation);
      }
      if (!pendingApply) {const fresh = button('Create a new preview',()=>void createPreview()); fresh.disabled = locked() || !currentChange(); previewHost.append(fresh);}
    }
    async function createPreview() {
      if (locked()) return;
      const change = currentChange(); if (!change) {announce(operationStatus,'Choose recordings, a contributor, credit fields and its replacement.',true); return;}
      const selection = {recording_ids:[...selected.keys()].sort()}, mine = ++operation;
      mutationBusy = true; preview = receipt = completionCurrent = previewRef = null; confirmed = ''; failureConflicts = []; renderPreview(); sync(); announce(operationStatus,'Preparing the change. No song credits are being saved.');
      try {
        const data = await request('preview',{selection,change}); if (!scoped() || mine !== operation) return;
        const result = validPreview(data.preview,null,change);
        if (!result || !sameIds(result.selected_recording_ids,selection.recording_ids) || data.receipt !== null) throw new Error('The preview could not be verified.');
        preview = result; previewRef = {id:result.id,hash:result.hash}; updateLocation(); renderPreview();
        announce(operationStatus,result.can_apply ? 'Preview ready. Review every affected recording and credit change before applying.' : 'This preview needs attention before it can be applied.',!result.can_apply); focus(previewHost);
      } catch (error) {
        if (error.stale || dead || mine !== operation) return;
        failureConflicts = error.conflicts || []; announce(operationStatus,error.message,true);
      } finally { if (scoped() && mine === operation) {mutationBusy = false; renderPreview(); sync();} }
    }
    async function readPreview() {
      if (!scoped() || !authorized || mutationBusy || !previewRef) return;
      const expected = copy(previewRef), mine = ++operation; mutationBusy = true; confirmed = ''; sync(); renderRecovery();
      announce(operationStatus,'Checking the saved preview and current authority…');
      try {
        const data = await request('read_preview',{preview_id:expected.id,preview_hash:expected.hash}); if (!scoped() || mine !== operation) return;
        const result = validPreview(data.preview,expected), completed = data.receipt === null ? null : validReceipt(data.receipt,expected);
        if (!result || data.receipt !== null && !completed) throw new Error('The saved preview could not be verified.');
        preview = result; receipt = completed;
        if (completed) pendingApply = null;
        selected = new Map(result.records.filter(item=>item.selected).map(item=>[item.recording_id,item]));
        renderSelection(); renderPreview(); announce(operationStatus,completed ? 'The earlier application is confirmed.' : pendingApply ? 'The apply result is still uncertain. Retry the same frozen request to resolve it.' : 'Saved preview opened. Confirmation is required before applying.');
      } catch (error) { if (!error.stale && !dead && mine === operation) {preview = receipt = null; renderPreview(); announce(operationStatus,error.message,true);} }
      finally {if (scoped() && mine === operation) {mutationBusy = false; renderPreview(); sync();}}
    }
    async function applyPending() {
      if (!scoped() || !authorized || mutationBusy || !pendingApply) return;
      const payload = copy(pendingApply), expected = {id:payload.preview_id,hash:payload.preview_hash}, mine = ++operation;
      mutationBusy = true; renderPreview(); sync(); announce(operationStatus,'Applying the exact reviewed contributor change…');
      try {
        const data = await request('apply',payload); if (!scoped() || mine !== operation) return;
        const completed = validReceipt(data.receipt,expected);
        if (!completed || completed.request_id !== payload.request_id || typeof data.replayed !== 'boolean'
          || typeof data.current?.changed_since_apply !== 'boolean' || !Array.isArray(data.current.items) || data.current.items.length > 100
          || preview && !sameIds(completed.recordings.map(item=>item.recording_id),preview.affected_recording_ids)) throw new Error('The apply response could not be verified.');
        receipt = completed; completionCurrent = {changed_since_apply:data.current.changed_since_apply}; pendingApply = null;
        if (preview) {preview.can_apply = false; preview.state = 'applied';}
        announce(operationStatus,data.replayed ? 'The earlier application is confirmed. It was not applied again.' : 'The reviewed contributor change was saved.');
        renderPreview(); focus(previewHost); void loadList();
      } catch (error) {
        if (error.stale || dead || mine !== operation) return;
        if ([409,413,415,422].includes(error.status)) {
          pendingApply = null; confirmed = ''; if (preview) {preview.can_apply = false; preview.state = error.code === 'preview_expired' ? 'expired' : error.code === 'preview_applied' ? 'applied' : 'stale'; preview.conflicts = error.conflicts || [];}
          announce(operationStatus,error.code === 'preview_applied' ? 'This preview was already applied. Check its saved result before creating another change.' : 'This request was not applied. ' + error.message,true);
        } else announce(operationStatus,'The result could not be confirmed. Retry the same apply request or check its saved result; do not create a second change.',true);
      } finally {if (scoped() && mine === operation) {mutationBusy = false; renderPreview(); sync();}}
    }
    targetType.addEventListener('change',()=>{if (locked()) return; targetKind = targetType.value; newTarget.hidden = targetKind !== 'new'; targetPickerHost.hidden = targetKind !== 'existing'; invalidatePreview(); sync();});
    for (const field of [newName,newIpi,newPro]) field.addEventListener('input',()=>{if (!locked()) {invalidatePreview(); sync();}});
    form.addEventListener('submit',event=>{event.preventDefault(); void searchCatalog();});
    async function initialize() {
      if (!scoped()) return;
      await loadList(); if (!scoped() || !authorized) return;
      for (const picker of filterPickers) if (selectedFilters[picker.filterKey]) void picker.load(null,selectedFilters[picker.filterKey]);
      if (previewRef) await readPreview(); sync();
    }
    window.addEventListener('pagehide',()=>{
      suspended = true; epoch++; operation++; listAttempt++; authorized = false; mutationBusy = false; listBusy = false; confirmed = ''; clearTimeout(expiryTimer);
      for (const controller of requests) controller.abort(); requests.clear();
      page = preview = receipt = completionCurrent = source = replacement = null; selected.clear(); draftFields.clear();
      for (const picker of pickers) picker.clear(); newName.value = newIpi.value = newPro.value = ''; fieldControls.forEach(item=>{item.checked = false;});
      results.replaceChildren(); selectionList.replaceChildren(); previewHost.replaceChildren(); recovery.replaceChildren(); coverageHost.textContent = ''; pageLabel.textContent = '';
      announce(listStatus,'Return to this page to check current catalog access.'); announce(operationStatus,''); sync();
    });
    window.addEventListener('pageshow',()=>{if (dead || !suspended) return; suspended = false; void initialize();});
    window.addEventListener('popstate',()=>{if (scoped()) location.reload();});
    const controller = Object.freeze({refresh:initialize}); mounts.set(root,controller); sync(); renderSelection(); void initialize(); return controller;
  }
  window.VP3MusicCatalogReviewV1 = Object.freeze({mount});
  const boot = () => document.querySelectorAll('[data-catalog-review]').forEach(mount);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',boot,{once:true}); else boot();
})();
