/* Catalog review reads current workspace evidence; only a reviewed plan can apply. */
(() => {
  'use strict';
  if (window.VP3MusicCatalogReviewV1) return;
  const protocol = 'vp3_music_catalog_review_v1', mounted = new WeakMap();
  const groups = ['writers','publishers','performers'];
  const issues = ['all','credits','identifiers','artwork','audio','mapping'];
  const states = ['active','archived','all'];
  const fields = ['writers','publishers','performers','pro','ipi','writers_pro','writers_ipi','publishers_pro','publishers_ipi','label','isrc','iswc','artwork','audio','mapping','title'];
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const cursor = value => Number.isSafeInteger(value) && value >= 0;
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(value);
  const reference = value => typeof value?.preview_id === 'string' && /^[a-f0-9]{32}$/.test(value.preview_id)
    && typeof value.plan_hash === 'string' && /^[a-f0-9]{64}$/.test(value.plan_hash);
  const ids = values => Array.isArray(values) && values.length <= 50 && values.every(positive) && new Set(values).size === values.length;
  const linkedIds = values => Array.isArray(values) && values.length <= 400 && values.every(positive) && new Set(values).size === values.length;
  const text = (value, limit = 600) => typeof value === 'string' ? value.slice(0,limit) : '';
  const copy = value => JSON.parse(JSON.stringify(value));
  const sorted = values => [...values].sort((a,b) => a-b);
  const sameIds = (a,b) => ids(a) && ids(b) && JSON.stringify(sorted(a)) === JSON.stringify(sorted(b));
  const node = (tag, value = '', className = '') => {
    const item = document.createElement(tag); if (value !== '') item.textContent = String(value);
    if (className) item.className = className; return item;
  };
  const button = (label, action) => {
    const item = node('button',label); item.type = 'button'; item.addEventListener('click',action); return item;
  };
  function select(options, name) {
    const item = node('select'); item.id = name;
    for (const [value,label] of options) {const option=node('option',label);option.value=value;item.append(option);}
    return item;
  }
  function input(name, maximum, type = 'text') {
    const item=node('input');item.id=name;item.type=type;item.maxLength=maximum;return item;
  }
  function label(caption, control) {const item=node('label');item.append(node('span',caption),control);return item;}
  function status(host, message, error = false) {host.textContent=message;host.dataset.state=error?'error':'ready';host.hidden=!message;}
  function validFilters(value) {
    return value && typeof value.query === 'string' && [...value.query].length <= 190
      && issues.includes(value.issue) && states.includes(value.state) && cursor(value.after);
  }
  function validRow(row) {
    return positive(row?.catalog_track_id) && typeof row.title === 'string' && row.title.length <= 1000
      && ['archived','published','draft','unavailable'].includes(row.state) && Array.isArray(row.findings) && row.findings.length <= 40;
  }
  function validPlan(plan, config, expected) {
    return reference({preview_id:plan?.id,plan_hash:plan?.plan_hash}) && plan.owner_user_id === config.owner
      && plan.workspace_id === config.workspace && ['ready','blocked','expired','stale','committed'].includes(plan.status)
      && Number.isFinite(Date.parse(plan.expires_at)) && Array.isArray(plan.selected) && plan.selected.length <= 50
      && ids(plan.selected.map(row=>row?.catalog_track_id)) && ids(plan.changed) && ids(plan.unchanged)
      && sameIds([...plan.changed,...plan.unchanged],plan.selected.map(row=>row.catalog_track_id))
      && groups.includes(plan.change?.group) && Array.isArray(plan.blockers) && plan.blockers.length <= 1000
      && Array.isArray(plan.shared_works) && plan.shared_works.length <= 50
      && plan.shared_works.every(work=>Array.isArray(work.affected)&&work.affected.length<=400&&linkedIds(work.missing_catalog_track_ids))
      && plan.shared_works.reduce((count,work)=>count+work.affected.length,0)<=400
      && (!expected || plan.id === expected.preview_id && plan.plan_hash === expected.plan_hash);
  }
  function safeUrl(value, config, paths) {
    try {
      const url = new URL(value,location.href);
      return typeof value === 'string' && !value.includes('\\') && url.origin === location.origin && !url.username && !url.password
        && paths.some(path=>url.pathname.endsWith(path)) && url.searchParams.get('workspace') === String(config.workspace) ? url : null;
    } catch (_) {return null;}
  }
  function mount(root) {
    if (mounted.has(root)) return mounted.get(root);
    const config={owner:Number(root.dataset.owner),workspace:Number(root.dataset.workspace),csrf:root.dataset.csrf,endpoint:root.dataset.endpoint,library:root.dataset.libraryUrl};
    if (!positive(config.owner)||!positive(config.workspace)||typeof config.csrf!=='string'||!config.csrf) return null;
    let initial;try{initial=JSON.parse(root.dataset.filters||'{}');}catch(_){return null;}
    if(!validFilters(initial))return null;
    let endpoint;try{endpoint=new URL(config.endpoint,location.href);}catch(_){return null;}
    if(endpoint.origin!==location.origin||!endpoint.pathname.endsWith('/api/music-catalog-review-v1.php')||endpoint.search||endpoint.hash)return null;
    const storageKey='vp3.catalog-review.v1:'+config.owner+':'+config.workspace;
    const blankDraft=()=>({group:'writers',source:'',target_kind:'existing',target_party_id:'',name:'',ipi:'',pro:'',party_query:''});
    let filters={...copy(initial),query:initial.query.trim()},selected=[],draft=blankDraft(),pendingPreview=null,savedReference=null,uncertainCommit=false,savedReadError=false;
    let page=null,selectedRows=[],sourceOptions=[],targetRows=[],targetPage=null,plan=null,receipt=null;
    let generation=0,listAttempt=0,selectionAttempt=0,partyAttempt=0,operation=0,authorized=false,busy=false,selectionLoading=false,dead=false;
    const controllers=new Set();
    try {
      const saved=JSON.parse(sessionStorage.getItem(storageKey)||'null');
      if(saved?.owner===config.owner&&saved.workspace===config.workspace&&saved.csrf===config.csrf&&ids(saved.selected)
        &&groups.includes(saved.draft?.group)&&['existing','new'].includes(saved.draft.target_kind)
        &&['source','target_party_id','name','ipi','pro','party_query'].every(key=>typeof saved.draft[key]==='string'&&saved.draft[key].length<=1000)) {
        selected=saved.selected;draft=saved.draft;
        if(reference(saved.reference))savedReference=saved.reference;
        uncertainCommit=saved.uncertain_commit===true&&Boolean(savedReference);
        const pending=saved.pending_preview;
        if(uuid(pending?.request_id)&&ids(pending.catalog_track_ids)&&pending.change?.kind==='replace_party'
          &&groups.includes(pending.change.group)&&uuid(pending.change.source?.party_id)&&typeof pending.change.source.role==='string'
          &&pending.change.source.role.length<=100&&['existing','new'].includes(pending.change.target?.kind))pendingPreview=pending;
      }
    }catch(_){}
    function persist() {
      try{sessionStorage.setItem(storageKey,JSON.stringify({owner:config.owner,workspace:config.workspace,csrf:config.csrf,
        selected,draft,pending_preview:pendingPreview,reference:savedReference,uncertain_commit:uncertainCommit}));}
      catch(_){status(operationStatus,'This browser could not keep the current review for a reload. Keep this tab open until its result is confirmed.',true);}
    }
    function scoped() {return !dead&&root.isConnected&&root.dataset.owner===String(config.owner)&&root.dataset.workspace===String(config.workspace)&&root.dataset.csrf===config.csrf;}
    function withdraw(message) {
      generation++;controllers.forEach(controller=>controller.abort());controllers.clear();authorized=false;dead=true;
      selected=[];selectedRows=[];sourceOptions=[];targetRows=[];plan=null;receipt=null;draft=blankDraft();pendingPreview=null;savedReference=null;uncertainCommit=false;
      try{sessionStorage.removeItem(storageKey);}catch(_){}
      root.replaceChildren(node('h1','Catalog review is unavailable'),node('p',message,'mcr-notice'),button('Reload page',()=>location.reload()));
    }
    async function request(action, fields, timeout = 20000) {
      if(!scoped()||document.hidden)throw Object.assign(new Error('The review context changed.'),{stale:true});
      const epoch=generation,controller=new AbortController();controllers.add(controller);
      const timer=setTimeout(()=>controller.abort(),timeout);
      try{
        const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,
          headers:{'Content-Type':'application/json','Accept':'application/json'},
          body:JSON.stringify({...fields,protocol,csrf_token:config.csrf,workspace_id:config.workspace,action})});
        let data;try{data=await response.json();}catch(_){throw new Error('The server result could not be confirmed.');}
        if(!scoped()||generation!==epoch||document.hidden)throw Object.assign(new Error('The review context changed.'),{stale:true});
        if(!response.ok||data?.ok!==true){
          const error=Object.assign(new Error([401,403,419].includes(response.status)?'Your account or workspace access changed. Reload before continuing.'
            :data?.code==='upgrade_required'?'Catalog review needs a database upgrade. Ask an administrator to complete it.'
            :text(data?.error)||'The catalog request could not be confirmed.'),{status:response.status,code:data?.code});
          if([401,403,419].includes(response.status))withdraw(error.message);throw error;
        }
        if(data.protocol!==protocol||data.owner_user_id!==config.owner||data.workspace?.id!==config.workspace){
          withdraw('The account or workspace changed. Reload before continuing.');throw Object.assign(new Error('Scope changed.'),{stale:true});
        }
        return data;
      }finally{clearTimeout(timer);controllers.delete(controller);}
    }
    const heading=node('header','','mcr-heading');heading.append(node('p','MUSIC LIBRARY','mcr-kicker'),node('h1','Review catalog'),
      node('p','Find song details to review, open the exact field, and check contributor changes across selected songs.'));
    const catalogForm=node('form','','mcr-filters'),query=input('mcrQuery',190,'search');query.value=filters.query;
    const issue=select(issues.map(value=>[value,({all:'All review areas',credits:'Credits',identifiers:'Identifiers',artwork:'Artwork',audio:'Audio',mapping:'Catalog identity'})[value]]),'mcrIssue');issue.value=filters.issue;
    const state=select([['active','Active songs'],['archived','Archived songs'],['all','Active and archived']],'mcrState');state.value=filters.state;
    const search=node('button','Search catalog');search.type='submit';
    const reset=button('Reset filters',()=>{query.value='';issue.value='all';state.value='active';void searchCatalog();});
    const filterActions=node('div','','mcr-actions');filterActions.append(search,reset);
    catalogForm.append(label('Search song or album',query),label('Review area',issue),label('Songs',state),filterActions);
    const listStatus=node('p','','mcr-status');listStatus.setAttribute('role','status');
    const privateArea=node('div','','mcr-private');privateArea.hidden=true;
    const results=node('div','','mcr-results');results.dataset.reviewResults='';
    const pagination=node('nav','','mcr-pagination');pagination.setAttribute('aria-label','Catalog result pages');
    const firstPage=button('First page',()=>{filters.after=0;void loadList(true);});
    const nextPage=button('Continue catalog',()=>{if(page?.pagination.has_more){filters.after=page.pagination.next_after;void loadList(true);}});
    nextPage.dataset.reviewNext='';const pageCaption=node('span');pagination.append(firstPage,pageCaption,nextPage);
    const selectionSection=node('section','','mcr-selection');selectionSection.setAttribute('aria-label','Selected songs');
    const selectionHeading=node('h2','Selected songs'),selectionSummary=node('p'),selectionStatus=node('p','','mcr-status');selectionStatus.setAttribute('role','status');
    const selectPage=button('Select this page',()=>changeSelection([...new Set([...selected,...(page?.items||[]).map(row=>row.catalog_track_id)])]));
    const clearSelection=button('Clear selection',()=>changeSelection([]));
    const selectionActions=node('div','','mcr-actions');selectionActions.append(selectPage,clearSelection);
    const selectionDetails=node('details'),selectionDetailsHeading=node('summary','Review selected songs'),selectionList=node('ul','','mcr-selected-list');selectionDetails.append(selectionDetailsHeading,selectionList);
    selectionSection.append(selectionHeading,selectionSummary,selectionActions,selectionStatus,selectionDetails);
    const batch=node('section','','mcr-batch');batch.setAttribute('aria-labelledby','mcrBatchTitle');const batchTitle=node('h2','Replace a contributor');batchTitle.id='mcrBatchTitle';
    batch.append(batchTitle,node('p','Choose an exact saved credit and its replacement. A preview shows every affected song before you apply the change. Credit roles stay the same.'));
    const draftFields=node('fieldset','','mcr-draft');draftFields.append(node('legend','Contributor change'));
    const group=select([['writers','Writers'],['publishers','Publishers'],['performers','Performers / production']],'mcrGroup');group.value=draft.group;
    const source=select([['','Choose a saved credit']],'mcrSource');
    const targetKind=select([['existing','Saved contributor'],['new','New contributor details']],'mcrTargetKind');targetKind.value=draft.target_kind;
    const existingTarget=node('div','','mcr-target'),partyQuery=input('mcrPartyQuery',190,'search');partyQuery.value=draft.party_query;
    const partySearch=button('Search contributors',()=>{draft.party_query=partyQuery.value;persist();void loadParties('');});
    const partyNext=button('More contributors',()=>{if(targetPage?.has_more)void loadParties(targetPage.next_after);});partyNext.hidden=true;
    const partyResults=node('div','','mcr-party-results'),partyStatus=node('p','','mcr-status');partyStatus.setAttribute('role','status');
    const chosenTarget=node('p','','mcr-muted');existingTarget.append(label('Find a workspace contributor',partyQuery),partySearch,partyStatus,partyResults,partyNext,chosenTarget);
    const newTarget=node('div','','mcr-new-target'),name=input('mcrTargetName',190),ipi=input('mcrTargetIpi',32),pro=input('mcrTargetPro',120);
    name.value=draft.name;ipi.value=draft.ipi;pro.value=draft.pro;
    newTarget.append(label('Contributor name',name),label('IPI / CAE, if known',ipi),label('PRO / collecting society, if known',pro));
    draftFields.append(label('Credit section',group),label('Saved credit to replace',source),label('Replacement',targetKind),existingTarget,newTarget);
    const previewButton=button('Preview contributor change',()=>void preview());previewButton.dataset.reviewPreview='';
    const operationStatus=node('p','','mcr-status');operationStatus.setAttribute('role','status');
    const recovery=node('div','','mcr-actions'),planHost=node('section','','mcr-plan');planHost.dataset.reviewPlan='';planHost.setAttribute('aria-live','polite');
    batch.append(draftFields,previewButton,operationStatus,recovery,planHost);
    privateArea.append(results,pagination,selectionSection,batch);root.replaceChildren(heading,catalogForm,listStatus,privateArea);
    function focusResult(element) {if(!scoped()||document.hidden)return;element.tabIndex=-1;element.focus({preventScroll:true});element.scrollIntoView({block:'start',behavior:'auto'});}
    function invalidate() {operation++;plan=null;receipt=null;savedReference=null;pendingPreview=null;savedReadError=false;renderPlan();persist();}
    function draftChanged() {
      if(uncertainCommit||busy)return;
      draft={...draft,group:group.value,source:source.value,target_kind:targetKind.value,name:name.value,ipi:ipi.value,pro:pro.value};
      invalidate();syncControls();
    }
    function sourceChoice() {return sourceOptions.find(option=>option.group===draft.group&&JSON.stringify([option.party_id,option.role])===draft.source);}
    function syncControls() {
      const locked=!authorized||busy||uncertainCommit;
      draftFields.disabled=locked||selected.length===0||selectionLoading;
      selectPage.disabled=locked||!page?.items.length;clearSelection.disabled=locked||!selected.length;
      previewButton.disabled=locked||selectionLoading||!selected.length||!sourceChoice()
        ||(draft.target_kind==='existing'?!uuid(draft.target_party_id):!draft.name.trim());
      newTarget.hidden=draft.target_kind!=='new';existingTarget.hidden=draft.target_kind!=='existing';
      for(const item of results.querySelectorAll('[data-review-select]')){item.checked=selected.includes(Number(item.dataset.reviewSelect));item.disabled=locked;}
      for(const item of selectionList.querySelectorAll('button'))item.disabled=locked;
      firstPage.disabled=!authorized||filters.after===0;nextPage.disabled=!authorized||!page?.pagination.has_more;
      firstPage.hidden=filters.after===0;
      const choice=targetRows.find(item=>item.party_id===draft.target_party_id);
      chosenTarget.textContent=choice?'Replacement selected: '+text(choice.name,190):draft.target_party_id?'A saved contributor is selected. The preview will show its current details.':'Choose a contributor below or enter corrected details.';
      for(const radio of partyResults.querySelectorAll('input'))radio.checked=radio.value===draft.target_party_id;
    }
    function updateSourceOptions() {
      source.replaceChildren(node('option','Choose a saved credit'));source.firstElementChild.value='';
      for(const option of sourceOptions.filter(item=>item.group===draft.group)){
        const item=node('option',text(option.name,190)+' · '+(text(option.role,100)||'No role saved')+' · '+option.catalog_track_ids.length+' selected song'+(option.catalog_track_ids.length===1?'':'s'));
        item.value=JSON.stringify([option.party_id,option.role]);source.append(item);
      }
      if(draft.source&&!sourceChoice()){
        const unavailable=node('option','Previously selected credit is unavailable');unavailable.value=draft.source;unavailable.disabled=true;source.append(unavailable);
      }
      source.value=draft.source;syncControls();
    }
    function destination(value, field) {
      const url=safeUrl(value,config,['/music-library.php','/music-file-repair.php']);if(!url)return null;
      if(url.pathname.endsWith('/music-library.php')){
        if(!positive(Number(url.searchParams.get('edit'))))return null;
        const token=field||url.searchParams.get('review_field');if(token&&!fields.includes(token))return null;
        if(token)url.searchParams.set('review_field',token);
        for(const [key,value]of Object.entries({review_return:'1',review_q:filters.query,review_issue:filters.issue,review_state:filters.state,review_after:filters.after}))url.searchParams.set(key,String(value));
        url.hash='editor';
      }
      return url;
    }
    function editorLink(value, caption, field) {
      const url=destination(value,field);if(!url)return node('span',caption);
      const link=node('a',caption);link.href=url.href;
      if(url.pathname.endsWith('/music-file-repair.php')){link.target='_blank';link.rel='noopener';link.append(document.createTextNode(' ↗'));link.setAttribute('aria-label',caption+' (opens in a new tab)');}
      return link;
    }
    function renderResults() {
      results.replaceChildren();
      if(!page)return;
      if(!page.items.length)results.append(node('p',page.pagination.has_more?'No matching findings in this part of the catalog. Continue to check the next songs.':'No songs match these review filters.','mcr-empty'));
      for(const row of page.items){
        const article=node('article','','mcr-row'),heading=node('div','','mcr-row-heading');
        const checkbox=node('input');checkbox.type='checkbox';checkbox.dataset.reviewSelect=String(row.catalog_track_id);checkbox.setAttribute('aria-label','Select '+text(row.title,300));
        checkbox.addEventListener('change',()=>changeSelection(checkbox.checked?[...selected,row.catalog_track_id]:selected.filter(id=>id!==row.catalog_track_id)));
        const title=node('div');title.append(node('h3',text(row.title,300)||'Untitled song'),node('p',({draft:'Draft',published:'Published',archived:'Archived',unavailable:'Unavailable'})[row.state]+(row.album?.title?' · '+text(row.album.title,190):''),'mcr-muted'));
        const selectionControl=node('label','','mcr-select-control');selectionControl.append(checkbox);heading.append(selectionControl,title);article.append(heading);
        const findings=node('ul','','mcr-findings');
        for(const finding of row.findings){const item=node('li');item.append(editorLink(finding.url,text(finding.label,190)||'Review detail',finding.field),node('span',text(finding.detail,800)));findings.append(item);}
        if(!row.findings.length)article.append(node('p','No review findings in these areas. Saved details are not independent verification of rights or identifiers.','mcr-muted'));
        else article.append(findings);
        article.append(editorLink(row.editor_url,'Open song details'));results.append(article);
      }
      pageCaption.textContent=page.items.length+' song'+(page.items.length===1?'':'s')+' shown'+(page.pagination.has_more?' · more to check':' · end of these results');
      nextPage.textContent=page.items.length?'Next results':'Continue catalog';syncControls();
    }
    function renderSelection() {
      selectionSummary.textContent=selected.length+' of 50 songs selected. Selection stays with this workspace while you browse result pages.';
      selectionDetails.hidden=!selected.length;selectionDetailsHeading.textContent='Review '+selected.length+' selected song'+(selected.length===1?'':'s');selectionList.replaceChildren();
      for(const id of selected){const row=selectedRows.find(item=>item.catalog_track_id===id),item=node('li');
        item.append(row?editorLink(row.editor_url,text(row.title,300)):node('span','Unavailable selected song '+id),
          button('Remove',()=>{changeSelection(selected.filter(value=>value!==id));selectionHeading.tabIndex=-1;selectionHeading.focus();}));selectionList.append(item);}
      syncControls();
    }
    function changeSelection(next) {
      if(!authorized||busy||uncertainCommit)return;
      next=sorted([...new Set(next)]);
      if(!ids(next)){status(selectionStatus,'Choose at most 50 songs for one reviewed change. Your previous selection is kept.',true);syncControls();return;}
      selected=next;if(!selected.length)draft.source='';invalidate();renderSelection();return loadSelection();
    }
    function updateLocation() {
      try{const url=new URL(config.library,location.href);if(url.origin!==location.origin)return;
        for(const[key,value]of Object.entries({workspace:config.workspace,tab:'tracks',review:'1',q:filters.query,issue:filters.issue,state:filters.state,after:filters.after}))url.searchParams.set(key,String(value));
        history.replaceState(null,'',url.href);}catch(_){}
    }
    async function searchCatalog() {
      const next={query:query.value.trim(),issue:issue.value,state:state.value,after:0};
      if(!validFilters(next)){status(listStatus,'Choose valid catalog filters.',true);return;}
      filters=next;await loadList();
    }
    async function loadList(focusResults = false) {
      const attempt=++listAttempt,requested=copy(filters);page=null;results.replaceChildren();status(listStatus,'Checking this workspace’s catalog…');nextPage.disabled=true;
      try{const data=await request('list',requested);
        if(attempt!==listAttempt)return;
        if(!validFilters(data.filters)||Object.keys(requested).some(key=>data.filters[key]!==requested[key])||!Array.isArray(data.items)||data.items.length>25||!data.items.every(validRow)
          ||typeof data.pagination?.has_more!=='boolean'||data.pagination.has_more&&(!positive(data.pagination.next_after)||data.pagination.next_after<=requested.after))throw new Error('The catalog page could not be verified.');
        authorized=true;page=data;privateArea.hidden=false;updateLocation();renderResults();
        status(listStatus,'Checked '+Number(data.pagination.scanned||0)+' catalog song'+(data.pagination.scanned===1?'':'s')+' in this page. Missing optional details are review information.');
        if(focusResults)focusResult(results);
      }catch(error){if(error.stale||dead||attempt!==listAttempt)return;status(listStatus,error.message,true);listStatus.append(button('Retry catalog',()=>void loadList()));}
      finally{if(scoped())syncControls();}
    }
    async function loadSelection() {
      const attempt=++selectionAttempt,requested=[...selected];selectionLoading=true;sourceOptions=[];syncControls();
      if(!requested.length){selectedRows=[];selectionLoading=false;updateSourceOptions();renderSelection();status(selectionStatus,'');persist();return;}
      status(selectionStatus,'Checking the selected songs and their saved credits…');
      try{const data=await request('read',{catalog_track_ids:requested});if(attempt!==selectionAttempt||!sameIds(requested,selected))return;
        const result=data.selection;
        if(!Array.isArray(result?.items)||result.items.length>50||!result.items.every(validRow)||!ids(result.unavailable_catalog_track_ids)
          ||!sameIds([...result.items.map(row=>row.catalog_track_id),...result.unavailable_catalog_track_ids],requested)
          ||!Array.isArray(result.source_options)||result.source_options.length>7500||!result.source_options.every(item=>groups.includes(item.group)&&uuid(item.party_id)&&typeof item.role==='string'&&item.role.length<=100&&ids(item.catalog_track_ids)))throw new Error('The selected song details could not be verified.');
        selectedRows=result.items;sourceOptions=result.source_options;
        status(selectionStatus,result.unavailable_catalog_track_ids.length?'Some selected songs are unavailable. Remove them or restore access before preparing a change.':'Selected credits checked against this workspace.',result.unavailable_catalog_track_ids.length>0);
      }catch(error){if(error.stale||dead||attempt!==selectionAttempt)return;selectedRows=[];sourceOptions=[];status(selectionStatus,error.message,true);selectionStatus.append(button('Retry selected songs',()=>void loadSelection()));}
      finally{if(scoped()&&attempt===selectionAttempt){selectionLoading=false;updateSourceOptions();renderSelection();persist();}}
    }
    async function loadParties(after) {
      const attempt=++partyAttempt,searchText=partyQuery.value.trim();draft.party_query=searchText;persist();targetRows=[];targetPage=null;partyResults.replaceChildren();partyNext.hidden=true;status(partyStatus,'Searching saved contributors…');
      try{const data=await request('parties',{query:searchText,after});if(attempt!==partyAttempt)return;
        if(!Array.isArray(data.items)||data.items.length>25||!data.items.every(item=>uuid(item?.party_id)&&typeof item.name==='string')||typeof data.pagination?.has_more!=='boolean'
          ||data.pagination.has_more&&(typeof data.pagination.next_after!=='string'||!data.pagination.next_after))throw new Error('The contributor search could not be verified.');
        targetRows=data.items;targetPage=data.pagination;
        for(const party of targetRows){const radio=node('input');radio.type='radio';radio.name='mcrTargetParty';radio.value=party.party_id;radio.checked=draft.target_party_id===party.party_id;
          radio.addEventListener('change',()=>{draft.target_party_id=party.party_id;invalidate();syncControls();});
          const choice=node('label','','mcr-party-choice'),facts=node('span');facts.append(node('strong',text(party.name,190)),node('small','IPI / CAE: '+(text(party.ipi,32)||'Not recorded')+' · PRO: '+(text(party.pro,120)||'Not recorded')));choice.append(radio,facts);partyResults.append(choice);}
        partyNext.hidden=!targetPage.has_more;status(partyStatus,targetRows.length?targetRows.length+' saved contributors shown.':'No saved contributors match this search.');syncControls();
      }catch(error){if(!error.stale&&!dead&&attempt===partyAttempt)status(partyStatus,error.message,true);}
    }
    function frozenInput() {
      const source=sourceChoice();if(!source||!selected.length)return null;
      return {request_id:crypto.randomUUID(),catalog_track_ids:sorted(selected),change:{kind:'replace_party',group:draft.group,
        source:{party_id:source.party_id,role:source.role},target:draft.target_kind==='existing'?{kind:'existing',party_id:draft.target_party_id}
          :{kind:'new',name:draft.name.trim(),ipi:draft.ipi.trim(),pro:draft.pro.trim()}}};
    }
    function renderRecovery() {
      recovery.replaceChildren();
      if(uncertainCommit&&savedReference){recovery.append(button('Retry applying reviewed changes',()=>void commit()),button('Check saved result',()=>void loadPlan()));}
      else if(pendingPreview)recovery.append(button('Retry preview',()=>void preview()));
      else if(savedReference&&savedReadError)recovery.append(button('Retry saved review',()=>void loadPlan()));
      for(const control of recovery.querySelectorAll('button'))control.disabled=busy;
    }
    async function preview() {
      if(!authorized||busy||uncertainCommit||selectionLoading)return;
      if(!pendingPreview){try{pendingPreview=frozenInput();}catch(_){status(operationStatus,'A secure request could not be created. Reload before continuing.',true);return;}}
      if(!pendingPreview)return;
      const frozen=copy(pendingPreview),attempt=++operation;let completed=false;busy=true;plan=null;receipt=null;savedReference=null;persist();renderPlan();syncControls();renderRecovery();status(operationStatus,'Preparing the reviewed change. No song details have been changed.');
      try{const data=await request('preview',frozen);if(attempt!==operation)return;
        if(!validPlan(data.plan,config)||!sameIds(data.plan.selected.map(row=>row.catalog_track_id),frozen.catalog_track_ids))throw new Error('The preview could not be verified.');
        plan=data.plan;savedReference={preview_id:plan.id,plan_hash:plan.plan_hash};pendingPreview=null;completed=true;persist();renderPlan();
        status(operationStatus,plan.can_commit?'Preview ready. Check the affected songs before applying it.':'This preview needs attention before it can be applied.',!plan.can_commit);
      }catch(error){if(error.stale||dead||attempt!==operation)return;
        if(error.status===409){pendingPreview=null;persist();status(operationStatus,'This preview request conflicts with saved information. Your draft is kept; create a new preview.',true);}
        else status(operationStatus,'Preview was not confirmed. Your draft is kept. '+error.message,true);
      }finally{if(scoped()&&attempt===operation){busy=false;syncControls();renderPlan();renderRecovery();if(completed)focusResult(planHost);}}
    }
    function creditFacts(before,after) {
      const table=node('table','','mcr-change-table'),caption=node('caption','Reviewed credit details');table.append(caption);
      const head=node('thead'),headRow=node('tr');for(const value of ['Detail','Before','After'])headRow.append(node('th',value));head.append(headRow);table.append(head);
      const body=node('tbody');for(const[key,title]of [['name','Contributor'],['ipi','IPI / CAE'],['pro','PRO / society'],['role','Credit role']]){const row=node('tr');
        for(const[value,index]of [[title,0],[text(before?.[key],190)||'Not recorded',1],[text(after?.[key],190)||'Not recorded',2]]){const cell=node('td',value);cell.dataset.label=['Detail','Before','After'][index];row.append(cell);}body.append(row);}
      table.append(body);return table;
    }
    function renderPlan() {
      planHost.replaceChildren();renderRecovery();
      if(receipt){planHost.dataset.reviewState='committed';planHost.append(node('h2','Contributor change applied'),
        node('p',receipt.changed.length+' song'+(receipt.changed.length===1?'':'s')+' updated. '+receipt.unchanged.length+' selected song'+(receipt.unchanged.length===1?' was':'s were')+' unchanged.'),
        node('p','Saved '+new Date(receipt.committed_at).toLocaleString()+'.','mcr-muted'));return;}
      if(!plan){planHost.dataset.reviewState='empty';return;}
      planHost.dataset.reviewState=plan.status;planHost.append(node('h2','Review the proposed change'),
        node('p',plan.changed.length+' selected song'+(plan.changed.length===1?' will':'s will')+' change; '+plan.unchanged.length+' will stay unchanged.'),
        node('p','This preview expires '+new Date(plan.expires_at).toLocaleString()+'.','mcr-muted'));
      if(plan.change?.source&&plan.change?.target)planHost.append(creditFacts(plan.change.source,{...plan.change.target,role:plan.change.source.role}));
      const songDetails=node('details');songDetails.open=true;songDetails.append(node('summary','Selected songs ('+plan.selected.length+')'));
      const songs=node('ul','','mcr-plan-songs');for(const row of plan.selected){const item=node('li');item.append(editorLink(row.editor_url,text(row.title,300)),node('span',row.changed?'Credit will be replaced':'No matching credit will change','mcr-muted'));songs.append(item);}songDetails.append(songs);planHost.append(songDetails);
      const missing=new Set();
      for(const work of plan.shared_works){const section=node('details','','mcr-work');section.open=true;section.append(node('summary','Shared composition: '+(text(work.title,190)||'Untitled composition')),
        node('p','The writer or publisher credit belongs to this composition. Every linked recording must be included in the review.','mcr-muted'));
        const list=node('ul','','mcr-plan-songs');for(const row of work.affected){const item=node('li');item.append(editorLink(row.editor_url,text(row.title,300)),node('span',row.archived?'Archived · review required':row.selected?'Included in this selection':'Outside this selection','mcr-muted'));list.append(item);}section.append(list);planHost.append(section);
        for(const id of work.missing_catalog_track_ids)missing.add(id);
      }
      if(plan.blockers.length){const notices=node('div','','mcr-notice');notices.setAttribute('role','status');const list=node('ul');for(const blocker of plan.blockers)list.append(node('li',text(blocker.message,1200)));notices.append(node('h3','Resolve before applying'),list);planHost.append(notices);}
      const actions=node('div','','mcr-actions');
      if(missing.size){const union=[...new Set([...selected,...missing])];if(union.length<=50){const add=button('Add linked songs ('+missing.size+')',()=>{const loaded=changeSelection(union);status(operationStatus,'Linked songs added. Create a new preview to review the complete selection.');void loaded?.then(()=>{if(scoped()&&!document.hidden){const next=previewButton.disabled?group:previewButton;next.focus();next.scrollIntoView({block:'nearest'});}});});add.dataset.reviewAddLinked='';add.disabled=busy||uncertainCommit;actions.append(add);}
        else planHost.append(node('p','This shared change exceeds the 50-song review limit. Keep the current draft and review the composition with a workspace administrator.','mcr-notice'));}
      if(plan.can_commit&&plan.status==='ready'&&!uncertainCommit){const apply=button('Apply reviewed changes',()=>void commit());apply.dataset.reviewApply='';apply.disabled=busy||Date.parse(plan.expires_at)<=Date.now();actions.append(apply);}
      if(!uncertainCommit){const again=button('Create new preview',()=>{pendingPreview=null;savedReference=null;void preview();});again.disabled=busy||selectionLoading||!sourceChoice();actions.append(again);}
      planHost.append(actions);
    }
    function validReceipt(value, expected) {
      return value?.preview_id===expected.preview_id&&value.plan_hash===expected.plan_hash&&Number.isFinite(Date.parse(value.committed_at))
        &&ids(value.changed)&&ids(value.unchanged)&&Array.isArray(value.results)&&value.results.length<=50
        &&value.results.every(row=>positive(row?.catalog_track_id)&&uuid(row.recording_id));
    }
    async function loadPlan() {
      if(!authorized||busy||!savedReference)return;
      const expected=copy(savedReference),attempt=++operation;busy=true;savedReadError=false;syncControls();renderRecovery();status(operationStatus,'Checking the saved review and its current result…');
      try{const data=await request('read',expected);if(attempt!==operation)return;
        if(!validPlan(data.plan,config,expected))throw new Error('The saved review could not be verified.');
        plan=data.plan;
        if(data.receipt){if(!validReceipt(data.receipt,expected))throw new Error('The saved result could not be verified.');receipt=data.receipt;uncertainCommit=false;}
        persist();renderPlan();status(operationStatus,receipt?'The saved contributor change is confirmed.':uncertainCommit?'The apply result is not yet confirmed. Retry the same reviewed change to resolve it.'
          :plan.can_commit?'Saved review reopened. Check it before applying.':'This saved review cannot be applied now. Your draft is kept; create a new preview.',!receipt&&!plan.can_commit);
      }catch(error){if(error.stale||dead||attempt!==operation)return;plan=null;savedReadError=true;renderPlan();
        if(!uncertainCommit&&[404,410].includes(error.status)){savedReference=null;persist();}
        status(operationStatus,'The saved review could not be opened. '+error.message,true);
      }finally{if(scoped()&&attempt===operation){busy=false;syncControls();renderPlan();renderRecovery();}}
    }
    async function commit() {
      if(!authorized||busy||!savedReference||(!uncertainCommit&&(!plan?.can_commit||plan.status!=='ready')))return;
      const expected=copy(savedReference),attempt=++operation;uncertainCommit=true;busy=true;persist();syncControls();renderPlan();renderRecovery();status(operationStatus,'Applying only the reviewed contributor change…');
      focusResult(operationStatus);
      try{const data=await request('commit',expected,30000);if(attempt!==operation)return;
        if(!validReceipt(data.receipt,expected)||plan&&!sameIds(data.receipt.changed,plan.changed))throw new Error('The saved change could not be verified.');
        receipt=data.receipt;uncertainCommit=false;persist();renderPlan();status(operationStatus,'Contributor change saved. The catalog and selected credits are being refreshed.');
        void loadList();void loadSelection();
      }catch(error){if(error.stale||dead||attempt!==operation)return;
        if([409,410,422].includes(error.status)){uncertainCommit=false;if(plan){plan.status=error.status===410?'expired':'stale';plan.can_commit=false;}persist();renderPlan();
          status(operationStatus,'The reviewed change was not applied. Your draft is kept. Check the latest songs and create a new preview. '+error.message,true);}
        else status(operationStatus,'The apply result was not confirmed. Keep this reviewed request and retry it; do not create a second change. '+error.message,true);
      }finally{if(scoped()&&attempt===operation){busy=false;syncControls();renderPlan();renderRecovery();focusResult(receipt?planHost:operationStatus);}}
    }
    async function initialize() {
      if(!scoped()||document.hidden)return;
      await loadList();if(!authorized||!scoped())return;
      await loadSelection();if(savedReference)await loadPlan();else if(pendingPreview){status(operationStatus,'A preview request was not confirmed before this page closed. Retry the same preview or edit the draft.',true);renderRecovery();}
      syncControls();renderSelection();
    }
    catalogForm.addEventListener('submit',event=>{event.preventDefault();void searchCatalog();});
    group.addEventListener('change',()=>{if(busy||uncertainCommit)return;draft.group=group.value;draft.source='';invalidate();updateSourceOptions();});
    source.addEventListener('change',draftChanged);targetKind.addEventListener('change',draftChanged);
    for(const control of[name,ipi,pro])control.addEventListener('input',draftChanged);
    partyQuery.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();partySearch.click();}});
    document.addEventListener('visibilitychange',()=>{
      if(!scoped())return;
      if(document.hidden){generation++;operation++;listAttempt++;selectionAttempt++;partyAttempt++;controllers.forEach(controller=>controller.abort());controllers.clear();busy=false;authorized=false;selectionLoading=false;
        page=null;selectedRows=[];sourceOptions=[];targetRows=[];plan=null;receipt=null;results.replaceChildren();selectionList.replaceChildren();partyResults.replaceChildren();source.replaceChildren();chosenTarget.textContent='';planHost.replaceChildren();privateArea.hidden=true;status(listStatus,'Reopen this tab to check current catalog access.');}
      else void initialize();
    });
    window.addEventListener('pagehide',()=>{generation++;dead=true;controllers.forEach(controller=>controller.abort());controllers.clear();});
    const controller=Object.freeze({refresh:initialize});mounted.set(root,controller);syncControls();renderSelection();void initialize();return controller;
  }
  window.VP3MusicCatalogReviewV1=Object.freeze({mount});
  const boot=()=>document.querySelectorAll('[data-catalog-review]').forEach(mount);
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
})();
