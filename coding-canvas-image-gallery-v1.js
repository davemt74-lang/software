(() => {
  'use strict';
  const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
  const hash = /^[a-f0-9]{64}$/;
  const make = (tag,text = '',className = '') => {const el = document.createElement(tag);el.textContent = text;el.className = className;return el;};
  const button = (text,action) => {const el = make('button',text);el.type = 'button';el.addEventListener('click',action);return el;};
  function create({host,getContext,getBridge,request,editInChat}) {
    const box = make('details','','vp3-image-gallery'),summary = make('summary','Images'),status = make('p'),grid = make('div','','vp3-image-gallery-grid');
    status.setAttribute('role','status');
    const refresh = button('Refresh images',() => void load(false)),more = button('Load earlier images',() => void load(true));
    const controls = make('div','','vp3-image-gallery-actions');controls.append(refresh,more);
    const areasPanel = make('fieldset','','vp3-image-gallery-areas'),areasLegend = make('legend','Image areas'),areaLabel = make('label','Image area'),areaPicker = make('select');areaLabel.append(areaPicker);
    const areaCurrent = make('p'),areaCandidate = make('p','Choose “Use in app” on a saved image below.'),areaStatus = make('p');areaStatus.setAttribute('role','status');
    const areaApply = button('Use selected image',event => {if (event.isTrusted) void saveArea('select',candidateId);});
    const areaClear = button('Clear image area',event => {if (event.isTrusted) void saveArea('select',null);});
    const areaUndo = button('Undo image choice',event => {if (event.isTrusted) void saveArea('undo',null);});
    const areaReload = button('Reload image areas',() => void loadAreas());
    const areaRecover = button('Recover last image choice',event => {if (event.isTrusted) void saveArea('recover',null);});
    const areaPreview = button('Preview current image',() => {const area = areaView?.areas.find(a => a.name === areaPicker.value);if (area?.image_id) void show(area.image_id);});
    const areaChat = button('Edit this image in Chat',async event => {
      if(!event.isTrusted||!current()||areaBusy||typeof editInChat!=='function')return;
      const area=areaView?.areas.find(a=>a.name===areaPicker.value);if(!area?.available)return;
      const version=epoch;areaBusy=true;update();areaStatus.textContent='Checking the selected app image…';
      try{
        const data=await request('image_chat_target',{...fields(),area:area.name,expected_selection:areaView.revision_token});
        if(!current(version))return;
        if(await editInChat(data.app_image)!==true)throw Error('Open the original private Chat and finish its current action before attaching this image.');
        areaStatus.textContent='Image attached to Chat.';
      }catch(error){if(current(version))areaStatus.textContent=error.message;}
      finally{if(current(version)){areaBusy=false;update();}}
    });
    const areaActions = make('div','','vp3-image-gallery-actions');areaActions.append(areaApply,areaPreview,areaChat,areaUndo,areaClear,areaReload,areaRecover);
    areasPanel.append(areasLegend,areaLabel,areaCurrent,areaCandidate,areaActions,areaStatus);
    const sourceLabel = make('p','Choose an image to create a variation.'),promptLabel = make('label','Describe your edit'),prompt = make('textarea');
    prompt.rows = 3;prompt.maxLength = 4000;promptLabel.append(prompt);
    const edit = button('Create variation',event => {if (event.isTrusted) void vary();}),editingInfo = make('p');
    const attached = button('Use attached photo',() => {chosen = selected?.reference?.id || '';sourceLabel.textContent = selected?.reference?.title || 'Attached photo';update();});
    const reuse = make('details'),reuseList = make('div','','vp3-image-gallery-reuse'),reuseStatus = make('p');reuseStatus.setAttribute('role','status');
    const reuseMore = button('More earlier images',() => void loadReuse(true)),reuseSave = button('Allow selected images in this version',event => {if (event.isTrusted) void saveReuse();});
    const reuseReload = button('Reload approved images',() => void loadReuse(false));
    reuse.append(make('summary','Reuse images from earlier versions'),make('p','Select up to 20 saved images for this version. This does not enable generation, editing, automatic requests or phone access.'),reuseList,reuseMore,reuseSave,reuseReload,reuseStatus);
    const dialog = make('dialog','','vp3-image-gallery-viewer'),close = button('Close image',() => dialog.close()),full = make('img'),caption = make('p');
    full.alt = '';dialog.append(close,full,caption);dialog.addEventListener('close',() => {full.removeAttribute('src');});
    box.append(summary,status,controls,areasPanel,grid,attached,sourceLabel,promptLabel,editingInfo,make('p','A variation uses your AI credits and creates a new private image. Your original is kept.'),edit,reuse,dialog);host.append(box);
    let selected = null,boundBridge = null,epoch = 0,busy = false,writing = false,chosen = '',cursor,ended = false,timer = 0,disposed = false,initialized = false;
    let reuseToken = null,reuseCursor = null,reuseBusy = false,reuseBlocked = false;
    let areaView = null,areaBusy = false,areaBlocked = false,candidateId = null;
    const cards = new Map(),previews = new Map(),choices = new Set(),reuseRows = new Map();
    const current = (version = epoch) => !disposed && version === epoch && selected && selected.key === getContext()?.key && boundBridge === getBridge();
    const fields = () => ({canvas_id:selected.canvasId,revision:selected.revision,expected_permission:selected.permission});
    function update() {
      const active = current() && selected.canGenerate === true && !!boundBridge;
      refresh.disabled = !active || busy || writing;more.disabled = refresh.disabled;more.hidden = ended || cursor === undefined;
      edit.disabled = !active || busy || writing || selected?.canEdit !== true || !chosen || prompt.value.trim().length < 3;
      prompt.disabled = !active || writing || selected?.canEdit !== true;
      editingInfo.textContent = active && selected?.canEdit !== true ? 'Editing is off for this version. The owner can enable it in Image generation.' : '';
      editingInfo.hidden = !editingInfo.textContent;
      attached.hidden = !selected?.reference;attached.disabled = !active || writing || selected?.canEdit !== true;
      reuse.hidden = selected?.canManage !== true;reuseSave.disabled = !active || reuseBusy || reuseBlocked || !reuseToken;
      reuseMore.hidden = !reuseCursor;reuseMore.disabled = reuseBusy;reuseReload.disabled = reuseBusy;
      for (const row of reuseRows.values()) row.input.disabled = reuseBusy || reuseBlocked;
      areasPanel.hidden = !boundBridge?.hasAreas;
      const area = areaView?.areas.find(a => a.name === areaPicker.value),areaDisabled = !active || areaBusy || areaBlocked || !areaView || !area;
      areaPicker.disabled = !active || areaBusy;areaApply.disabled = areaDisabled || !candidateId;areaClear.disabled = areaDisabled || !area.has_selection;areaUndo.disabled = areaDisabled || !area.can_undo;
      areaChat.hidden=typeof editInChat!=='function';areaChat.disabled=areaDisabled||!area?.available||selected?.canEdit!==true;
      areaPreview.disabled = !active || !area?.available;areaReload.disabled = !active || areaBusy;
      areaRecover.hidden = boundBridge?.pendingSelection?.() !== true;areaRecover.disabled = !active || areaBusy;
      areaCurrent.textContent = area ? area.available ? 'Last loaded choice: ' + area.title + (area.can_undo ? ' · Previous: ' + area.previous_title : '') : area.has_selection ? 'The saved image is unavailable. Choose another image.' : 'No saved image in this area.' : 'This app has no saved image areas.';
      for (const card of cards.values()) {card.inApp.hidden = !boundBridge?.hasAreas;card.inApp.disabled = !active || !card.job.image_available || areaBusy;}
    }
    function schedule() {
      clearTimeout(timer);
      if (!box.open || document.hidden || !current() || ![...cards.values()].some(c => ['queued','generating','paused'].includes(c.job.status))) return;
      timer = setTimeout(() => void poll(),2000);
    }
    async function poll() {
      const version = epoch,bridge = boundBridge;
      try {for (const card of cards.values()) if (['queued','generating','paused'].includes(card.job.status)) {const job = await bridge.status(card.job.id);if (!current(version)) return;render(job);}}
      catch (error) {if (current(version)) status.textContent = error.message;}
      if (current(version)) schedule();
    }
    function render(job) {
      let card = cards.get(job.id);
      if (!card) {
        const root = make('article','','vp3-image-gallery-card'),title = make('strong'),state = make('p'),lineage = make('p'),image = make('img');image.hidden = true;
        const preview = button('Preview',() => void show(job.id)),use = button('Use as reference',() => {chosen = job.id;sourceLabel.textContent = 'Selected: ' + cards.get(job.id).job.title;update();});
        const source = button('View source image',() => void show(cards.get(job.id).job.source_id));
        const inApp = button('Use in app',() => {candidateId = job.id;areaCandidate.textContent = 'Selected image: ' + cards.get(job.id).job.title;update();areasPanel.scrollIntoView({block:'nearest'});areaApply.focus();});
        root.append(title,state,lineage,image,preview,inApp,use,source);card = {root,title,state,lineage,image,preview,use,source,inApp};cards.set(job.id,card);grid.append(root);
      }
      card.job = job;card.title.textContent = job.title;card.state.textContent = job.status + (job.message ? ' · ' + job.message : '');
      card.lineage.textContent = job.source_revision && job.source_revision !== selected.revision ? 'Approved from version ' + job.source_revision
        : job.operation === 'edit' ? 'Variation · original preserved' : 'Original';
      card.preview.disabled = !job.image_available;card.use.disabled = !job.image_available || !selected.canEdit || writing;
      card.source.hidden = !uuid.test(job.source_id || '');
      card.inApp.hidden = !boundBridge?.hasAreas;card.inApp.disabled = !job.image_available || areaBusy;
      card.root.dataset.imageId = job.id;
    }
    async function thumbnail(id,version = epoch) {
      const bridge = boundBridge;
      const pixels = previews.get(id) || await bridge.pixels(id);if (!current(version)) return null;
      previews.delete(id);previews.set(id,pixels);
      while (previews.size > 4) {const oldest = previews.keys().next().value;previews.delete(oldest);const old = cards.get(oldest);old?.image.removeAttribute('src');if (old) old.image.hidden = true;}
      const card = cards.get(id);if (card) {card.image.src = pixels.data;card.image.alt = pixels.title;card.image.hidden = false;}
      return pixels;
    }
    async function thumbnails(jobs,version) {
      for (const job of jobs.filter(job => job.image_available).slice(0,2)) {
        if (!current(version) || !box.open) return;
        try {await thumbnail(job.id,version);} catch {}
      }
    }
    async function show(id) {
      const version = epoch;status.textContent = 'Loading image…';
      try {
        const pixels = await thumbnail(id,version);if (!pixels || !current(version)) return;
        full.src = pixels.data;full.alt = pixels.title;caption.textContent = pixels.title;status.textContent = '';
        if (!dialog.open) dialog.showModal();close.focus();
      } catch (error) {if (current(version)) status.textContent = error.message;}
    }
    async function load(older) {
      if (!current() || busy || !selected.canGenerate || !boundBridge || older && ended) return;
      const version = epoch,bridge = boundBridge;busy = true;status.textContent = 'Loading images…';update();
      try {
        const jobs = await bridge.list(older && cursor ? {before:cursor} : {});if (!current(version)) return;
        if (!older) {cards.clear();grid.replaceChildren();cursor = undefined;ended = false;}
        jobs.forEach(render);if (older || cursor === undefined) {cursor = jobs.at(-1)?.id;ended = jobs.length < 12;}
        status.textContent = cards.size ? '' : 'No images yet. Generate one in your app, or approve an image from an earlier version.';schedule();
        void thumbnails(jobs,version);
        if (boundBridge.hasAreas && !areaView && !areaBusy) void loadAreas();
      } catch (error) {if (current(version)) status.textContent = error.message;}
      finally {if (current(version)) {busy = false;update();}}
    }
    async function loadAreas() {
      if (!current() || !boundBridge?.hasAreas || areaBusy) return;
      const version = epoch,prior = areaPicker.value;areaBusy = true;areaStatus.textContent = 'Loading image areas…';update();
      try {const value = await boundBridge.selections();if (!current(version)) return;areaView = value;areaBlocked = false;areaPicker.replaceChildren();
        for (const area of value.areas) {const option = make('option',area.label);option.value = area.name;areaPicker.append(option);}if (value.areas.some(a => a.name === prior)) areaPicker.value = prior;
        areaStatus.textContent = value.areas.length ? 'Choices are saved for this app version. Selecting an image uses no generation credits.' : 'Ask the Coding Agent to add named image areas to this app.';
      } catch (error) {if (current(version)) {areaBlocked = true;areaStatus.textContent = error.message;}}
      finally {if (current(version)) {areaBusy = false;update();}}
    }
    async function saveArea(operation,id) {
      if (!current() || areaBusy || operation !== 'recover' && (!areaView || areaBlocked)) return;
      const version = epoch,area = areaPicker.value,expected = areaView?.revision_token;areaBusy = true;areaStatus.textContent = 'Saving image choice…';update();
      try {const options = {expected_revision:expected};const value = operation === 'recover' ? await boundBridge.recoverSelection() : operation === 'undo' ? await boundBridge.undo(area,options) : await boundBridge.select(area,id,options);
        if (!current(version)) return;areaView = value;areaBlocked = false;areaStatus.textContent = value.applied === false ? 'That choice was already recorded. A later choice has been kept.' : 'Image choice saved. No image was generated.';
      } catch (error) {if (current(version)) {areaBlocked = true;areaStatus.textContent = error.message;}}
      finally {if (current(version)) {areaBusy = false;update();}}
    }
    areaPicker.addEventListener('change',update);
    async function vary() {
      if (edit.disabled || !current()) return;
      const version = epoch,bridge = boundBridge,source = chosen,text = prompt.value;writing = true;status.textContent = 'Saving image request…';update();
      try {const job = await bridge.edit({source,prompt:text});if (!current(version)) return;render(job);status.textContent = job.status;prompt.value = '';schedule();}
      catch (error) {if (current(version)) status.textContent = error.message;}
      finally {if (current(version)) {writing = false;update();}}
    }
    function acceptReuse(data,older) {
      if (!Array.isArray(data?.rows) || data.rows.length > 32 || !Array.isArray(data.selected) || data.selected.length > 20
        || !hash.test(data.revision_token || '') || data.selected.some(id => !uuid.test(id))
        || data.rows.some(row => !uuid.test(row?.id || '') || typeof row.title !== 'string' || row.source_revision !== null && !Number.isSafeInteger(row.source_revision))
        || data.next_before !== null && !uuid.test(data.next_before || '')) throw new Error('The earlier images could not be verified.');
      if (!older) {choices.clear();data.selected.forEach(id => choices.add(id));reuseRows.clear();reuseList.replaceChildren();reuseBlocked = false;}
      else if (reuseToken !== data.revision_token) throw new Error('The approved images changed. Reload before saving.');
      reuseToken = data.revision_token;reuseCursor = data.next_before;
      for (const row of data.rows) if (!reuseRows.has(row.id)) {
        const label = make('label'),input = make('input');input.type = 'checkbox';input.checked = choices.has(row.id);
        input.addEventListener('change',() => {if (input.checked && choices.size >= 20) {input.checked = false;reuseStatus.textContent = 'Choose at most 20 images.';return;}input.checked ? choices.add(row.id) : choices.delete(row.id);});
        const preview = button('Preview ' + row.title,async () => {
          const version = epoch;
          try {const result = await request('image_reuse_pixels',{...fields(),generation_id:row.id});if (!current(version)) return;
            const pixels = result.image_pixels;
            if (pixels?.id !== row.id || typeof pixels.title !== 'string' || typeof pixels.data !== 'string' || pixels.data.length > 34952558
              || !/^data:image\/png;base64,[a-z0-9+/]+={0,2}$/i.test(pixels.data)) throw new Error('The earlier image could not be verified.');
            full.src = pixels.data;full.alt = pixels.title;caption.textContent = pixels.title;if (!dialog.open) dialog.showModal();close.focus();
          } catch (error) {if (current(version)) reuseStatus.textContent = error.message;}
        });
        preview.disabled = row.available === false;
        label.append(input,make('span',row.title + (row.source_revision ? ' · version ' + row.source_revision : '') + (row.available === false ? ' · unavailable' : '')));const item = make('div');item.append(label,preview);reuseList.append(item);reuseRows.set(row.id,{input});
      }
    }
    async function loadReuse(older) {
      if (!current() || !selected.canManage || !selected.canGenerate || reuseBusy) return;
      const version = epoch;reuseBusy = true;reuseStatus.textContent = 'Loading earlier images…';update();
      try {const result = await request('image_reuse_catalog',{...fields(),...(older && reuseCursor ? {before:reuseCursor} : {})});if (!current(version)) return;acceptReuse(result.image_reuse,older);reuseStatus.textContent = reuseRows.size ? '' : 'No earlier saved images.';}
      catch (error) {if (current(version)) {reuseBlocked = true;reuseStatus.textContent = error.message;}}
      finally {if (current(version)) {reuseBusy = false;update();}}
    }
    async function saveReuse() {
      if (!current() || reuseSave.disabled) return;
      let version = epoch;reuseBusy = true;reuseStatus.textContent = 'Saving approved images…';update();
      try {const result = await request('image_reuse_save',{...fields(),expected_collection:reuseToken,selected:[...choices]});if (!current(version)) return;acceptReuse(result.image_reuse,false);reuseStatus.textContent = 'Approved images saved. No images were generated.';
        version = ++epoch;clearTimeout(timer);busy = writing = false;full.removeAttribute('src');if (dialog.open) dialog.close();
        cards.clear();grid.replaceChildren();previews.clear();cursor = undefined;ended = false;chosen = '';sourceLabel.textContent = 'Choose an image to create a variation.';await load(false);
        for (const id of result.image_reuse.selected) if (current(version) && !cards.has(id)) {const job = await boundBridge.status(id);if (current(version)) render(job);}}
      catch (error) {if (current(version)) {reuseBlocked = true;reuseStatus.textContent = error.message;}}
      finally {if (current(version)) {reuseBusy = false;update();}}
    }
    function bind(context) {
      const bridge = context ? getBridge() : null;
      if (initialized && context?.key === selected?.key && boundBridge === bridge) return;
      initialized = true;
      epoch++;clearTimeout(timer);selected = context;boundBridge = bridge;chosen = '';busy = writing = reuseBusy = reuseBlocked = areaBusy = areaBlocked = false;cursor = undefined;ended = false;reuseToken = reuseCursor = null;
      areaView = null;candidateId = null;areaPicker.replaceChildren();areaCandidate.textContent = 'Choose “Use in app” on a saved image below.';areaStatus.textContent = '';
      cards.clear();previews.clear();reuseRows.clear();choices.clear();grid.replaceChildren();reuseList.replaceChildren();prompt.value = '';full.removeAttribute('src');if (dialog.open) dialog.close();
      box.hidden = !context;status.textContent = context?.canGenerate ? '' : 'Apply a tested app version and enable image generation to use its gallery.';sourceLabel.textContent = 'Choose an image to create a variation.';reuseStatus.textContent = '';update();if (box.open && context?.canGenerate) void load(false);
    }
    box.addEventListener('toggle',() => {if (box.open) void load(false);else clearTimeout(timer);});
    reuse.addEventListener('toggle',() => {if (reuse.open && !reuseToken) void loadReuse(false);});
    prompt.addEventListener('input',update);
    const visibility = () => {if (!document.hidden && box.open && current()) void load(false);else clearTimeout(timer);};document.addEventListener('visibilitychange',visibility);
    bind(null);
    return Object.freeze({bind,setBlocked:value => bind(value ? null : getContext()),
      close:() => {disposed = true;epoch++;clearTimeout(timer);document.removeEventListener('visibilitychange',visibility);full.removeAttribute('src');previews.clear();cards.clear();box.remove();}});
  }
  window.VP3CanvasImageGalleryV1 = Object.freeze({create});
})();
