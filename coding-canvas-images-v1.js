(() => {
  'use strict';
  const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
  const hash = /^[a-f0-9]{64}$/;
  const states = new Set(['queued','generating','paused','completed','failed','cancelled','withdrawn','file_unavailable','uncertain']);
  const triggers = ['startup','event','timer'];
  const eventKey = /^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$/;
  const referenceId = value => typeof value === 'string' && (uuid.test(value) || /^attached:[a-f0-9]{64}$/.test(value));
  const cleanJob = value => {
    if (!uuid.test(value?.id || '') || !uuid.test(value?.request_id || '') || !states.has(value?.status)
      || typeof value.title !== 'string' || typeof value.message !== 'string') throw new Error('The image status could not be verified.');
    return {id:value.id,request_id:value.request_id,trigger:triggers.includes(value.trigger) ? value.trigger : 'manual',
      status:value.status,title:value.title.slice(0,190),message:value.message.slice(0,600),
      operation:value.operation === 'edit' ? 'edit' : 'generate',source_id:referenceId(value.source_id) ? value.source_id : null,
      source_revision:Number.isSafeInteger(value.source_revision) && value.source_revision > 0 ? value.source_revision : null,
      image_available:value.image_available === true,saved_to_library:value.saved_to_library === true,
      created_at:typeof value.created_at === 'string' ? value.created_at.slice(0,40) : null,
      provider_started_at:typeof value.provider_started_at === 'string' ? value.provider_started_at.slice(0,40) : null,
      active_lease_expires_at:typeof value.active_lease_expires_at === 'string' ? value.active_lease_expires_at.slice(0,40) : null};
  };
  function createBridge({context,request,isCurrent,reply,report = () => {}}) {
    const fixed = Object.freeze({...context,automaticTriggers:Object.freeze(triggers.filter(trigger => context.automaticTriggers?.includes(trigger)))});
    const life = new AbortController();
    const advancing = new Map(),cache = new Map();
    const received = new Set();
    let generating = false,reads = 0,windowStart = Date.now(),readCount = 0;
    const current = () => !life.signal.aborted && isCurrent();
    const input = {canvas_id:fixed.canvasId,revision:fixed.revision,expected_permission:fixed.permission};
    const storageKey = 'vp3.canvas.images.v1:' + [fixed.owner,fixed.agent,fixed.canvasId,fixed.revision,fixed.sourceHash,fixed.permission].join(':');
    let pending = null;
    try {
      const saved = JSON.parse(sessionStorage.getItem(storageKey));
      if (uuid.test(saved?.request_id || '') && hash.test(saved?.option_hash || '')) pending = saved;
    } catch {}
    const keep = value => {
      pending = value;
      try {if (value) sessionStorage.setItem(storageKey,JSON.stringify(value));else sessionStorage.removeItem(storageKey);} catch {}
    };
    const call = async (action,fields = {}) => {
      if (!current() || !hash.test(fixed.permission || '')) throw new Error('Reopen this app to check its image permissions.');
      const result = await request(action,{...input,...fields},life.signal);
      if (!current()) throw new DOMException('This app closed.','AbortError');
      return result;
    };
    const remember = value => {
      const job = cleanJob(value);cache.set(job.id,{job,at:Date.now()});
      if (pending?.request_id === job.request_id) keep(null);
      if (cache.size > 24) cache.delete(cache.keys().next().value);
      return job;
    };
    const advance = job => {
      if (job.status !== 'queued' || advancing.has(job.id) || !current()) return;
      // Re-dispatching this exact canonical job is safe: the server lease and paid-attempt fence own execution.
      const work = call('image_advance',{generation_id:job.id}).then(result => remember(result.image_job)).catch(error => {
        if (current() && ![401,403,404,409,419].includes(error.status)) report('The image is still being checked. Use its saved status before requesting another image.');
      }).finally(() => advancing.delete(job.id));
      advancing.set(job.id,work);
    };
    const list = async (options = {}) => {
      if (!options || typeof options !== 'object' || Array.isArray(options) || Object.keys(options).some(key => key !== 'before')
        || options.before !== undefined && !uuid.test(options.before)) throw new Error('Choose an image from this app history.');
      const result = await call('image_list',options.before === undefined ? {} : {before:options.before});
      if (!Array.isArray(result.image_jobs) || result.image_jobs.length > 12) throw new Error('The image history could not be verified.');
      const jobs = result.image_jobs.map(remember);jobs.forEach(advance);return jobs;
    };
    async function generate(options,edit = false) {
      if (generating) throw new Error('Wait for this image request to be saved.');
      if (edit && fixed.editEnabled !== true) throw new Error('The owner has not enabled image editing for this app version.');
      if (!options || typeof options !== 'object' || Array.isArray(options) || Object.keys(options).some(key => !['prompt','title','size','background','automatic',...(edit ? ['source'] : [])].includes(key))
        || typeof options.prompt !== 'string' || options.prompt.trim().length < 3 || options.prompt.length > 4000
        || options.title !== undefined && (typeof options.title !== 'string' || options.title.length > 190)
        || options.size !== undefined && !['1024x1024','1536x1024','1024x1536'].includes(options.size)
        || options.background !== undefined && !['opaque','transparent'].includes(options.background)) throw new Error('Choose a prompt, title, image size and background.');
      if (edit && (!referenceId(options.source) || options.source.startsWith('attached:') && options.source !== fixed.referenceId)) throw new Error('Choose a saved image from this app or its approved attached photo.');
      let automatic;
      if (Object.hasOwn(options,'automatic')) {
        const value = options.automatic;
        if (!value || typeof value !== 'object' || Array.isArray(value) || Object.keys(value).some(key => !['trigger','key'].includes(key))
          || !triggers.includes(value.trigger) || typeof value.key !== 'string' || !eventKey.test(value.key)) throw new Error('Automatic images need an allowed trigger and a stable event key.');
        if (!fixed.automaticTriggers.includes(value.trigger)) throw new Error('The owner has not enabled this automatic image trigger for this app version.');
        automatic = {trigger:value.trigger,key:value.key};
      }
      generating = true;
      try {
        const normalized = {prompt:options.prompt.trim(),title:(options.title || '').trim(),size:options.size || '1024x1024',background:options.background || 'opaque',
          ...(automatic ? {automatic} : {}),...(edit ? {source:options.source} : {})};
        const digest = [...new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(JSON.stringify(normalized))))]
          .map(byte => byte.toString(16).padStart(2,'0')).join('');
        if (!current()) throw new DOMException('This app closed.','AbortError');
        // Do not replace an uncertain request with a new paid request, even after reload.
        if (pending) {
          const pendingId = pending.request_id,previousHash = pending.option_hash;
          const jobs = await list();
          const recovered = jobs.find(job => job.request_id === pendingId);
          if (recovered) {
            keep(null);advance(recovered);
            if (previousHash !== digest) throw new Error('The previous image request was recovered. Request the current image again with its own prompt and event key.');
            return recovered;
          }
          if (pending && pending.option_hash !== digest) throw new Error('The previous image request has an uncertain result. Recover it before changing its prompt, source image or event key.');
        }
        if (!pending) keep({request_id:crypto.randomUUID(),option_hash:digest});
        const requestId = pending.request_id;
        try {
          const result = await call(edit ? 'image_edit' : 'image_generate',{request_id:requestId,options:normalized});
          const job = remember(result.image_job);keep(null);advance(job);return job;
        } catch (error) {
          // A lost response never creates a second request. A read may recover the first one.
          if (current() && (!error.status || error.status >= 500)) {
            try {const recovered = (await list()).find(job => job.request_id === requestId);if (recovered) {keep(null);return recovered;}} catch {}
          } else if (error.status && error.status < 500) keep(null);
          throw error;
        }
      } finally {generating = false;}
    }
    const status = async id => {
      if (!uuid.test(id || '')) throw new Error('Choose an image from this app.');
      let job = cache.get(id);job = job && Date.now() - job.at < 500 ? job.job : remember((await call('image_status',{generation_id:id})).image_job);
      advance(job);return job;
    };
    const pixels = async id => {
      if (!uuid.test(id || '')) throw new Error('Choose an image from this app.');
      const result = await call('image_pixels',{generation_id:id}),value = result.image_pixels;
      if (value?.id !== id || typeof value.title !== 'string' || typeof value.data !== 'string'
        || value.data.length > 34952558 || !/^data:image\/png;base64,[a-z0-9+/]+={0,2}$/i.test(value.data)) throw new Error('The saved image could not be verified.');
      return {id:value.id,title:value.title.slice(0,190),data:value.data};
    };
    const choices = window.VP3CanvasImageSelectionsV1?.create({context:fixed,call,current,reply,report});
    const needChoices = () => {if (!choices) throw new Error('Reopen this app to load saved image choices.');return choices;};
    async function receive(data) {
      if (data?.kind !== 'image_rpc' || !current()) return false;
      if (!Number.isSafeInteger(data.id) || data.id < 1 || received.has(data.id)) return true;
      received.add(data.id);if (received.size > 256) received.delete(received.values().next().value);
      const respond = (value,error,pixels) => {if (current()) reply({kind:'image_result',id:data.id,value,error,pixels});};
      if (Date.now() - windowStart > 1000) {windowStart = Date.now();readCount = 0;}
      if (reads >= 6 || ++readCount > 12) {respond(null,'Wait a moment before checking images again.');return true;}
      reads++;
      try {
        if (data.action === 'generate') respond(await generate(data.options));
        else if (data.action === 'edit') respond(await generate(data.options,true));
        else if (data.action === 'list') respond(await list(data.before === undefined ? {} : {before:data.before}));
        else if (data.action === 'selections') respond(await needChoices().read());
        else if (data.action === 'select') respond(await needChoices().select(data.area,data.generationId,data.options));
        else if (data.action === 'undo') respond(await needChoices().undo(data.area,data.options));
        else if (['status','show'].includes(data.action) && uuid.test(data.generationId || '')) {
          if (data.action === 'show') {
            respond({shown:true},null,await pixels(data.generationId));
          } else {
            respond(await status(data.generationId));
          }
        } else throw new Error('Choose an image from this app.');
      } catch(error) {respond(null,error?.message || 'The image request could not be completed.');}
      finally {reads--;}
      return true;
    }
    // These methods stay in the trusted page; generated workers only receive the narrow RPC projection.
    return Object.freeze({receive,list,status,pixels,edit:options => generate(options,true),hasAreas:fixed.hasAreas === true && !!choices,
      selections:() => needChoices().read(),select:(area,id,options) => needChoices().select(area,id,options),undo:(area,options) => needChoices().undo(area,options),
      recoverSelection:() => needChoices().recover(),pendingSelection:() => choices?.pending() === true,startSelections:() => choices?.start(),
      close:() => {life.abort();cache.clear();choices?.close();}});
  }

  function createPermissions({host,request,getContext,onSaved}) {
    const make = (tag,text = '') => {const el = document.createElement(tag);el.textContent = text;return el;};
    const box = make('fieldset');box.className = 'vp3-coding-canvas-image-permissions';
    box.append(make('legend','Image generation'));
    const enabled = make('input');enabled.type = 'checkbox';
    const phone = make('input');phone.type = 'checkbox';
    const edit = make('input');edit.type = 'checkbox';
    const automatic = new Map(triggers.map(trigger => {const control = make('input');control.type = 'checkbox';return [trigger,control];}));
    const interval = make('input');interval.type = 'number';interval.min = '1';interval.max = '1440';interval.step = '1';
    const limit = make('input');limit.type = 'number';limit.min = '1';limit.max = '20';limit.step = '1';
    const label = (title,control) => {const el = make('label',title);el.className = 'vp3-coding-canvas-checkbox';el.prepend(control);return el;};
    const limitLabel = make('label','Maximum image requests per 24 hours');limitLabel.append(limit);
    const intervalLabel = make('label','Minimum time between timer images (minutes)');intervalLabel.append(interval);
    const save = make('button','Save image permissions');save.type = 'button';
    const reload = make('button','Reload image permissions');reload.type = 'button';reload.hidden = true;
    const status = make('p');status.setAttribute('role','status');status.className = 'vp3-coding-canvas-description';
    box.append(make('p','Allow this saved app version to use your Image Specialist and AI credits. Each request creates one medium-quality image, saved privately to your Media Library. Draft and test previews use labeled samples.'),
      make('p','These permissions also control saved image choices in the app. The phone permission includes choosing images, and each automatic switch also allows saved-image choices for that trigger. Selecting an existing image uses no generation credits.'),
      label('Allow image generation in this app',enabled),label('Allow edits using this app’s saved images and attached photo',edit),
      label('Also allow approved connected phones to generate images',phone),limitLabel,
      make('p','Automatic generation is optional. Choose when this app’s code may request images while the app is open. Automatic and button requests share the daily limit.'),
      label('Automatically generate when this app opens',automatic.get('startup')),
      label('Automatically generate on app events',automatic.get('event')),
      label('Automatically generate on a timer',automatic.get('timer')),intervalLabel,save,reload,status);
    host.append(box);
    let selected = null,busy = false,blocked = false;
    function controls() {
      box.hidden = !selected;const canManage = selected?.settings?.can_manage === true;
      for (const el of [enabled,phone,edit,limit,...automatic.values(),interval,save,reload]) el.disabled = busy || blocked || !canManage || selected?.settings?.available !== true;
      phone.disabled ||= !enabled.checked;
      edit.disabled ||= !enabled.checked;
      for (const el of automatic.values()) el.disabled ||= !enabled.checked;
      interval.disabled ||= !enabled.checked || !automatic.get('timer').checked;
      intervalLabel.hidden = !automatic.get('timer').checked;
      if (selected && !canManage) status.textContent = 'Open the owner Canvas editor to change image permissions.';
    }
    function bind(value) {
      selected = value ? {...value,settings:{...value.settings}} : null;
      enabled.checked = value?.settings?.enabled === true;phone.checked = value?.settings?.phone_enabled === true;
      edit.checked = value?.settings?.edit_enabled === true;
      for (const [trigger,control] of automatic) control.checked = value?.settings?.automatic_triggers?.includes(trigger) === true;
      interval.value = String((value?.settings?.timer_interval_seconds || 900)/60);
      limit.value = String(value?.settings?.daily_limit || 5);reload.hidden = true;
      status.textContent = value?.settings?.message || '';controls();
    }
    enabled.addEventListener('change',controls);
    automatic.get('timer').addEventListener('change',controls);
    async function write(action) {
      if (busy || !selected || getContext()?.key !== selected.key) return;
      const captured = selected;const count = Number(limit.value);
      if (action === 'save_image_permissions' && (!Number.isInteger(count) || count < 1 || count > 20)) {status.textContent = 'Choose a limit from 1 to 20 image requests per 24 hours.';return;}
      const minutes = Number(interval.value);
      if (action === 'save_image_permissions' && (!Number.isInteger(minutes) || minutes < 1 || minutes > 1440)) {status.textContent = 'Choose a timer interval from 1 to 1440 whole minutes.';return;}
      busy = true;controls();status.textContent = 'Checking image permissions…';
      try {
        const fields = {canvas_id:captured.canvasId,revision:captured.revision};
        if (action === 'save_image_permissions') Object.assign(fields,{expected_permission:captured.settings.revision_token,
          settings:{enabled:enabled.checked,phone_enabled:enabled.checked && phone.checked,edit_enabled:enabled.checked && edit.checked,daily_limit:count,
            automatic_triggers:enabled.checked ? [...automatic].filter(([,control]) => control.checked).map(([trigger]) => trigger) : [],
            timer_interval_seconds:minutes*60}});
        const result = await request(action,fields);
        if (selected !== captured || getContext()?.key !== captured.key) return;
        const settings = {...result.image_generation,can_manage:true};onSaved(settings);bind({...captured,settings});
        status.textContent = action === 'image_permissions' ? 'Image permissions refreshed.' : settings.enabled ? 'Image generation enabled for this app version.' : 'Image generation is off.';
      } catch(error) {if (selected === captured) {status.textContent = error.message;reload.hidden = false;}}
      finally {busy = false;controls();}
    }
    save.addEventListener('click',() => void write('save_image_permissions'));
    reload.addEventListener('click',() => void write('image_permissions'));
    return Object.freeze({bind,setBlocked:value => {blocked = value;controls();}});
  }
  function attachedReference(value) {
    if (!hash.test(value?.token || '') || value?.image?.available !== true || typeof value.image.title !== 'string') return null;
    return Object.freeze({id:'attached:'+value.token,title:value.image.title.slice(0,190)});
  }
  window.VP3CanvasImagesHostV1 = Object.freeze({createBridge,createPermissions,attachedReference});
})();
