(() => {
  'use strict';
  const channel = 'vp3.coding.canvas.v1';
  const stateLimit = 65536;
  const maxText = 32768;
  const sourceKeys = Object.freeze({music:'music',calendar:'calendar',products:'products',
    'public-products':'publicProducts','public-events':'publicEvents','public-booking':'publicBooking',
    'public-campaigns':'publicCampaigns','public-rewards':'publicRewards','public-media':'publicMedia'});
  const publicSourceKeys = Object.freeze(['publicProducts','publicEvents','publicBooking','publicCampaigns','publicRewards','publicMedia']);
  const unavailableSource = Object.freeze({status:'unavailable',rows:Object.freeze([])});
  const token = () => Array.from(crypto.getRandomValues(new Uint8Array(24)), byte => byte.toString(16).padStart(2,'0')).join('');
  const scriptData = value => JSON.stringify(value).replaceAll('<','\\u003c');
  function normalizeLibraryImage(image) {
    if (image?.available !== true || typeof image.title !== 'string' || image.title.length > 380 ||
      typeof image.data !== 'string' || image.data.length > 5592432
      || !/^data:image\/(?:jpeg|png|webp);base64,[a-z0-9+/]+={0,2}$/i.test(image.data)) return null;
    return {title:image.title,data:image.data};
  }

  function normalizeSource(command,value,basePath = '') {
    const unavailable = {payload:unavailableSource,links:[]};
    const publicCommand = command.startsWith('public-');
    const maxRows = command === 'calendar' ? 40 : publicCommand ? 24 : 30;
    if (!Object.hasOwn(sourceKeys,command) || !(value?.status === 'ready' || !publicCommand && value?.status === 'limited') ||
      !Array.isArray(value.rows) || value.rows.length > maxRows) {
      return unavailable;
    }
    const textFields = {
      music:['title','album','genre','visibility','played_at'],
      calendar:['title','start_at_utc','end_at_utc','timezone','recurrence'],
      products:['title','description','product_type','currency'],
      'public-products':['title','description','price_label','currency'],
      'public-events':['title','description','starts_at','location','status'],
      'public-booking':['title','description','timezone'],
      'public-campaigns':['title','description','merchant_name','cta_label','starts_at','ends_at'],
      'public-rewards':['title','description','value_label','campaign_title'],
      'public-media':['title','description','collection'],
    }[command];
    const flag = {music:'is_published',calendar:'all_day',products:'is_active'}[command];
    const quantity = {products:'price_cents','public-products':'price_cents','public-booking':'duration_minutes'}[command];
    const rows = [];
    const links = [];
    const ids = new Set();
    for (const row of value.rows) {
      const validId = command === 'products' ? Number.isSafeInteger(row?.id) && row.id > 0 :
        typeof row?.id === 'string' && /^[A-Za-z0-9_.:@-]{1,128}$/.test(row.id);
      if (!validId || ids.has(row.id)) return unavailable;
      const record = {id:row.id};
      ids.add(row.id);
      for (const key of textFields) {
        if (typeof row[key] === 'string') record[key] = row[key].slice(0,600);
      }
      if (flag && typeof row[flag] === 'boolean') record[flag] = row[flag];
      if (quantity && Number.isSafeInteger(row[quantity]) && row[quantity] >= 0) record[quantity] = row[quantity];
      if (command === 'calendar' && Number.isSafeInteger(row.event_id) && row.event_id > 0) record.event_id = row.event_id;
      if (command === 'music') {
        if (row.track_id === null || Number.isSafeInteger(row.track_id) && row.track_id > 0) record.track_id = row.track_id;
        for (const key of ['position_seconds','duration_seconds']) {
          if (Number.isFinite(row[key]) && row[key] >= 0) record[key] = row[key];
        }
      }
      const url = publicLink(command,row.url,basePath);
      if (url) links.push({id:row.id,url});
      rows.push(record);
    }
    return {payload:{status:value.status,rows},links};
  }

  function publicLink(command,href,basePath) {
    const routes = {
      'public-products':/^\/[a-z0-9][a-z0-9._-]{1,58}[a-z0-9]\/product\/[a-z0-9-]{1,80}$/,
      'public-events':/^\/[a-z0-9][a-z0-9._-]{1,58}[a-z0-9]$/,
      'public-booking':/^\/[a-z0-9][a-z0-9._-]{1,58}[a-z0-9]\/book\/[a-z0-9-]{1,80}$/,
      'public-campaigns':/^\/campaign\/[a-z0-9-]{1,80}$/,
      'public-rewards':/^\/campaign\/[a-z0-9-]{1,80}$/,
      'public-media':/^\/[a-z0-9][a-z0-9._-]{1,58}[a-z0-9]$/,
    };
    if (!Object.hasOwn(routes,command) || typeof href !== 'string' || href.length > 650 || !href.startsWith('/') ||
      href.startsWith('//') || href.includes('\\') || /[\x00-\x20\x7f]/.test(href)) return null;
    try {
      const target = new URL(href,location.origin);
      if (target.origin !== location.origin || target.username || target.password || target.search || target.hash ||
        target.pathname !== href || !target.pathname.startsWith(basePath + '/')) return null;
      return routes[command].test(target.pathname.slice(basePath.length)) ? target.pathname : null;
    } catch (_error) { return null; }
  }

  // This function runs in the trusted opaque iframe, with no app JavaScript on its DOM thread.
  function hostRuntime(payload, workerBootstrap, captureThumbnail, workflowBootstrap) {
    'use strict';
    const {channel,nonce,parentOrigin,artifact,state,workerKey,maxText,stateLimit,email,emailCheck,gmail,canSaveState,
      sources,openableSources,libraryImage,images} = payload;
    const clickable = new Set(['publicProducts','publicEvents','publicBooking','publicCampaigns','publicRewards','publicMedia']);
    const root = document.getElementById('app');
    root.inert = true;
    const appImage = libraryImage ? document.createElement('img') : null;
    if (appImage) {
      appImage.className = 'vp3-canvas-library-image';
      appImage.alt = libraryImage.title;
      appImage.decoding = 'async';
      appImage.src = libraryImage.data;
    }
    function placeLibraryImage() {
      if (!appImage) return;
      const slot = root.querySelector('div[data-canvas-library-image],section[data-canvas-library-image]');
      if (slot && appImage.parentNode !== slot) slot.append(appImage);
      else if (!slot && appImage.parentNode !== root) root.prepend(appImage);
    }
    const tags = new Set('h1 h2 h3 h4 h5 h6 div span p section article header footer main nav aside button input select optgroup option textarea label fieldset legend ul ol li dl dt dd table thead tbody tfoot tr td th caption details summary strong b em i small code pre kbd blockquote hr br output progress meter'.split(' '));
    const attributes = new Set('id class name value type checked disabled placeholder for min max step selected multiple hidden tabindex title role colspan rowspan open maxlength minlength rows cols readonly required autocomplete'.split(' '));
    const inputTypes = new Set('text search number date datetime-local time range color checkbox radio email url tel password month week'.split(' '));
    const events = ['click','input','change'];
    const listeners = new Map();
    const issued = new Map();
    const pending = new Set();
    const imagePending = new Map();
    const samples = new Map();
    const sampleEvents = new Map(),startupImages = new Map();
    const imageMode = ['live','sample'].includes(images?.mode) ? images.mode : 'unavailable';
    const imageTriggers = ['startup','event','timer'];
    const imageAutomatic = Object.freeze({triggers:Object.freeze(imageMode === 'sample' ? [...imageTriggers]
      : imageTriggers.filter(trigger => images?.automatic?.triggers?.includes(trigger))),
      timer_interval_seconds:Number.isSafeInteger(images?.automatic?.timer_interval_seconds) ? images.automatic.timer_interval_seconds : 900});
    const automaticImage = value => value && typeof value === 'object' && !Array.isArray(value)
      && Object.keys(value).every(key => ['trigger','key'].includes(key)) && imageTriggers.includes(value.trigger)
      && typeof value.key === 'string' && /^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$/.test(value.key);
    let imagesReady = false;
    const imageAreas = new Map(),sampleChoices = new Map(),sampleChoiceEvents = new Map();let sampleChoiceVersion = 0;
    const imageId = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
    const imageEditing = imageMode === 'sample' || imageMode === 'live' && images?.edit_enabled === true;
    const imageReference = imageEditing && /^attached:[a-f0-9]{64}$/.test(images?.reference?.id || '') && typeof images.reference.title === 'string'
      ? Object.freeze({id:images.reference.id,title:images.reference.title.slice(0,190)})
      : imageMode === 'sample' ? Object.freeze({id:'attached:'+'0'.repeat(64),title:'Preview reference photo'}) : null;
    // A local fixture is only rendered by the trusted host. App code never receives pixels.
    const samplePixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAUAAAAC0CAYAAADl5PURAAAFXElEQVR4nO3UQY5cRRBF0d6Tl8KEiSWWwQpYFgtiYCQ2YGRDicZuml9V/+eLyDiDM08p492X3/74/TPARC/pBwCkCCAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAMIGPv368W7pN1cggNDYI+ETwn8IIDR0RviEUAChnSviNzWCAghNXBm+qSEUQGhgZfwmRVAAobhE/KZEUAChOAG8jgBCYcn4TYigAEJR6fBNiKAAQlHp6AkgEJEO3oQI/vjLzwIIFaVjt3MAv4TvRgChmHTodo3g6/AJIBSVjtxuAXwrfAIIRaUjt0sA3wufAEJR6ch1D+CR8AkgFJWOXNcA3hM+AYSi0pHrFsBHwieAUFQ6cl0C+Ez4BBCKSkeuegDPCJ8AQlHpyFUN4JnhE0AoKh25agG8InwCCEWlI1clgFeGTwChqHTk0gFcET4BhKLSkUsFcGX4BBAKS4duZfwS4RNAKCwduxUBTIZPAKG4dPCuil86egIIDaSjd3YA07ETQGgmHb4z4peOnABCY13jl46bAMIGugUwHTUBhM10iF86ZgIIG6sav3TEBBAGET4BhNGS8UtHSwCBr4RPAGE84RNA4ETpOAkgsFw6SgIILJeOkQACy6UjJIDAcun4VPDy4acfPt+kPwS4Xjo6lfwrgEII+0rHpqI3AyiGsI90ZCr73wAKIfSUjksHhwMohtBDOiqdPBRAIYR60jHp6KkAiiHkpSPS2WkBFEJYKx2PHZweQDGEa6WjsZNLAyiEcJ50LHa0JIBiCI9LR2JnywMohHBMOg4TxAIohvC2dBQmKRFAIQThGx9AMWSidAQmKxtAIWR36fHTIIBiyG7So6dpAIWQztJjZ5MAiiGdpEfOxgEUQqpKj5tBARRDqkiPmuEBFEIS0mNGAMWQ5dIjRgCFkOXS40UAxZDl0qNFAIWQ5dJjRQDFkOXSI0UAhZDl0uNEAEtIDxHhQwDj0sNE+BDAEtJjRfgQwLj0eBE+BLCE9KARPu4jgEI4Rnps1COAYri99MioSwCFcFvpcVGfAIrhdtKjog8BFMJtpMdEPwJYRDoenaVHRF8CWEw6Jp2kx0N/AlhYOjBVpUfDPgSwgXRwqkiPhf0IYDPpCAkfOxHAptJREj52IIAbSIdK+OhKADeSDpfw0Y0AbiodM+GjAwHcXDpuwkdlAjhIOnjCRzUCOJDwwV8EcDjhYzIB5CvhYyIB5DvCxxQCyH8SPnYngBwifOxIALmL8LETAeRh6eOFR91uWAB5WvqY4ahvb1cAOVX6wOFb792rAHKJ9NHDkTsVQC6XHgJz3HubAsgy6XGwr0dvUgCJSA+G/s64QwEkKj0i+jnz/gSQMtLDoq6rbk4AKSc9Nuq4+tYEkNLSA2S/6L0mgLSQHiV7he9GAGknPVR6R+81AaSt9HjpG74bAWQL6UHTJ3qvCSBbSY+cHuG7EUC2lR7+ZOm/P0oA2V46BpOk//peAsgo6UDsKP2nzxBARkpHYwfpPzyDADJeOiSdpP/qbAIIf0vHpbL031xFAOEN6eBUkP6DFQQQ3pGOkPBdSwDhoHSYRO98Agh3SsdK+M4jgPCEdMBE7zkCCCdIR034HiOAcLJ06ETvOAGEiwhffQIIC4heTQIICwlfLQIIIaKXJ4AQJnw5AgiFiN5aAggFCd8aAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiM9Scy2nP17eKdtwAAAABJRU5ErkJggg==';
    function selectedImage(area,pixels,message = '') {
      const target = imageAreas.get(area);if (!target || !target.isConnected || target.dataset.canvasImageSlot !== area) return;
      if (pixels !== null && (!imageId.test(pixels?.id || '') || typeof pixels.title !== 'string' || typeof pixels.data !== 'string' || pixels.data.length > 34952558 || !/^data:image\/png;base64,[a-z0-9+/]+={0,2}$/i.test(pixels.data))) return;
      const figure = document.createElement('div');figure.dataset.canvasGeneratedImage = 'true';
      if (pixels) {const image = document.createElement('img');image.className = 'vp3-canvas-generated-image';image.alt = pixels.title;image.decoding = 'async';image.src = pixels.data;figure.append(image);}
      if (pixels || message) {const caption = document.createElement('p');caption.textContent = imageMode === 'sample' && pixels ? 'Preview sample · no image selected or credits used.' : pixels ? pixels.title : message;figure.append(caption);target.replaceChildren(figure);}
      else target.replaceChildren();
      workflow?.changed();
    }
    function sampleSelections() {
      return {revision_token:sampleChoiceVersion.toString(16).padStart(64,'0'),areas:[...imageAreas].map(([name,node]) => {
        const value = sampleChoices.get(name) || {},job = samples.get(value.current),previous = samples.get(value.previous);
        return {name,label:node.dataset.canvasImageLabel || name,image_id:job?.id || null,title:job?.title || '',has_selection:!!job,available:!!job,
          can_undo:!!previous,previous_image_id:previous?.id || null,previous_title:previous?.title || ''};
      })};
    }
    function finishImage(id,value,error,pixels) {
      const entry = imagePending.get(id);
      if (!entry) return;
      imagePending.delete(id);pending.delete(id);
      if (!error && entry.action === 'show') {
        try {
          if (pixels?.id !== entry.generationId || typeof pixels.title !== 'string' || typeof pixels.data !== 'string'
            || pixels.data.length > 34952558 || !/^data:image\/png;base64,[a-z0-9+/]+={0,2}$/i.test(pixels.data)) throw new Error();
          const slots = select(entry.selector);
          if (slots.length !== 1 || !['div','section','article','output'].includes(slots[0].localName) || [...imageAreas.values()].some(area => slots[0] === area || slots[0].contains(area))) throw new Error();
          const existing = root.querySelectorAll('[data-canvas-generated-image]');
          if ([...existing].filter(el => ![...imageAreas.values()].some(area => area.contains(el))).length >= 4-imageAreas.size && !slots[0].querySelector('[data-canvas-generated-image]')) throw new Error();
          const figure = document.createElement('div');figure.dataset.canvasGeneratedImage = 'true';
          const image = document.createElement('img');image.className = 'vp3-canvas-generated-image';image.alt = pixels.title;image.decoding = 'async';image.src = pixels.data;
          figure.append(image);
          const caption = document.createElement('p');caption.textContent = imageMode === 'sample' ? 'Preview sample · no image generated or credits used.' : pixels.title;
          figure.append(caption);slots[0].replaceChildren(figure);value = {shown:true};workflow?.changed();
        } catch {error = 'Choose one image container in this app. At most four images can be displayed.';value = null;}
      }
      // In particular, do not forward the trusted pixels field into the generated worker.
      reply('image_result',{id,value,error});
    }
    function sampleImage(data) {
      if (data.action === 'selections') {finishImage(data.id,sampleSelections());return;}
      if (['select','undo'].includes(data.action)) {
        const old = sampleChoices.get(data.area) || {current:null,previous:null},automatic = data.options?.automatic;
        const eventKey = automatic ? automatic.trigger + ':' + automatic.key + ':' + data.area : null;
        if (eventKey && sampleChoiceEvents.has(eventKey)) {const prior = sampleChoiceEvents.get(eventKey);finishImage(data.id,prior.id === data.generationId ? {...sampleSelections(),duplicate:true,applied:prior.version === sampleChoiceVersion} : null,prior.id === data.generationId ? null : 'This automatic choice already has a different image.');return;}
        if (data.options?.expected_revision && data.options.expected_revision !== sampleSelections().revision_token) {finishImage(data.id,null,'The saved image choices changed. Reload image areas before saving.');return;}
        const next = data.action === 'undo' ? old.previous : data.generationId;
        if (next !== null && !samples.has(next) || data.action === 'undo' && !next) {finishImage(data.id,null,'Choose an available sample image.');return;}
        sampleChoices.set(data.area,{current:next,previous:old.current});sampleChoiceVersion++;
        if (eventKey) sampleChoiceEvents.set(eventKey,{id:next,version:sampleChoiceVersion});
        const job = samples.get(next);selectedImage(data.area,job ? {id:job.id,title:job.title,data:samplePixel} : null);
        finishImage(data.id,{...sampleSelections(),applied:true,duplicate:false});return;
      }
      if (['generate','edit'].includes(data.action)) {
        if (data.action === 'edit' && !samples.has(data.options.source) && data.options.source !== imageReference?.id) {
          finishImage(data.id,null,'Choose a saved image from this app or its approved attached photo.');return;
        }
        const automatic = data.options?.automatic;
        const event = automatic ? automatic.trigger + ':' + automatic.key : null;
        const plan = JSON.stringify([data.options.prompt.trim(),data.options.title?.trim() || '',
          data.options.size || '1024x1024',data.options.background || 'opaque',data.action,data.options.source || null]);
        const previous = event ? sampleEvents.get(event) : null;
        if (previous && samples.has(previous.id)) {
          finishImage(data.id,previous.plan === plan ? samples.get(previous.id) : null,
            previous.plan === plan ? null : 'This app image request already has a different prompt.');return;
        }
        const id = crypto.randomUUID();
        const job = {id,request_id:id,trigger:automatic?.trigger || 'manual',operation:data.action === 'edit' ? 'edit' : 'generate',
          source_id:data.options.source || null,status:'completed',title:data.options?.title || 'Canvas preview sample',
          message:'Preview sample. No image was generated and no credits were used.',image_available:true,saved_to_library:false,sample:true};
        samples.set(id,job);if (samples.size > 48) samples.delete(samples.keys().next().value);
        if (event) {sampleEvents.set(event,{id,plan});if (sampleEvents.size > 24) sampleEvents.delete(sampleEvents.keys().next().value);}
        finishImage(data.id,job);
      } else if (data.action === 'list') {
        const jobs = [...samples.values()].reverse(),at = data.before === undefined ? -1 : jobs.findIndex(job => job.id === data.before);
        if (data.before !== undefined && at < 0) finishImage(data.id,null,'Choose an image from this app history.');
        else finishImage(data.id,jobs.slice(at+1,at+13));
      }
      else if (samples.has(data.generationId)) {
        const job = samples.get(data.generationId);
        finishImage(data.id,data.action === 'show' ? {shown:true} : job,null,
          data.action === 'show' ? {id:job.id,title:job.title,data:samplePixel} : null);
      } else finishImage(data.id,null,'Choose a sample image from this preview.');
    }
    let healthy = true;
    let started = false;
    let worker;
    let appUrl;
    let workerUrl;
    let monitor = 0;
    let heartbeat = Date.now();
    let windowStarted = heartbeat;
    let operations = 0;
    const send = (kind,data = {}) => parent.postMessage({channel,nonce,kind,...data},parentOrigin);
    const reply = (kind,data = {}) => worker?.postMessage({key:workerKey,kind,...data});
    const workflow=payload.workflowMode&&typeof workflowBootstrap==='function'?workflowBootstrap(root,{
      send,dispatch:dispatchControl,select,pending,healthy:()=>healthy,ready:()=>started&&!root.inert,mode:payload.workflowMode,
    }):null;
    const releaseUrls = () => {
      if (appUrl) URL.revokeObjectURL(appUrl);
      if (workerUrl) URL.revokeObjectURL(workerUrl);
      appUrl = workerUrl = null;
    };
    const fault = reason => {
      if (!healthy) return;
      healthy = false;
      clearInterval(monitor);
      worker?.terminate();
      releaseUrls();
      root.inert = true;
      send('error',{reason});
    };

    function markup(source) {
      const template = document.createElement('template');
      template.innerHTML = source;
      let count = 0;
      for (const el of template.content.querySelectorAll('*')) {
        if (++count > 1500) throw new Error('Canvas markup is too large.');
        if (!tags.has(el.localName) || el.namespaceURI !== 'http://www.w3.org/1999/xhtml') {
          el.remove();
          continue;
        }
        for (const attr of [...el.attributes]) {
          if (!attributes.has(attr.name) && !/^(?:aria|data)-[a-z][a-z0-9_-]*$/.test(attr.name)) el.removeAttribute(attr.name);
        }
        if (el.localName === 'button') el.type = 'button';
        if (el.localName === 'input' && !inputTypes.has(el.type)) el.type = 'text';
      }
      return template.content;
    }

    function select(selector) {
      if (typeof selector !== 'string' || !selector || selector.length > 200) throw new Error('Invalid canvas selector.');
      return [...root.querySelectorAll(selector)];
    }

    function handleWorker(event) {
      const data = event.data;
      if (!healthy || data?.key !== workerKey) return;
      if (Date.now() - windowStarted > 1000) { windowStarted = Date.now(); operations = 0; }
      if (++operations > 200) { fault('render'); return; }
      if (data.kind === 'heartbeat') heartbeat = Date.now();
      if (data.kind === 'error') fault(data.reason);
      if (data.kind === 'event_done') workflow?.done(data.gesture,data.id);
      if (data.kind === 'ready' && !started) {
        started = true;
        releaseUrls();
        setTimeout(() => {
          if (!healthy) return;
          if (emailCheck) {
            const rendered = root.innerText;
            const first = rendered.indexOf(emailCheck[0]);
            if (first < 0 || rendered.indexOf(emailCheck[1]) <= first || rendered.includes(emailCheck[2])) {
              send('email_test_failed');
              fault('render');
              return;
            }
          }
          if (typeof captureThumbnail === 'function') {
            send('thumbnail',{imageBase64:captureThumbnail(root)});
            clearInterval(monitor);
            worker.terminate();
            return;
          }
          send('ready',{emailWorkflowChecked:Boolean(emailCheck)});
          root.inert = false;
          imagesReady = true;
          // Startup code may ask early, but paid admission waits for a healthy, loaded app.
          for (const request of startupImages.values()) send('image_rpc',request);
          startupImages.clear();
        },200);
      }
      if (data.kind === 'on' && events.includes(data.event) && Number.isSafeInteger(data.id) && data.id > 0 && listeners.size < 120) {
        select(data.selector);
        listeners.set(data.id,{selector:data.selector,event:data.event});
      }
      if (data.kind === 'render') {
        const nodes = select(data.selector);
        if (['text','html'].includes(data.op) && nodes.some(el => [...imageAreas.values()].some(area => el === area || el.contains(area)))) throw new Error('Keep saved image areas intact.');
        if (typeof data.value === 'string' && data.value.length * nodes.length > maxText) throw new Error('Canvas render is too large.');
        if (data.op === 'text' && typeof data.value === 'string' && data.value.length <= maxText) {
          nodes.forEach(el => { el.textContent = data.value; });
        } else if (data.op === 'html' && typeof data.value === 'string' && data.value.length <= maxText) {
          const fragment = markup(data.value);
          if (nodes.length > 1) throw new Error('Canvas HTML requires one target.');
          nodes[0]?.replaceChildren(fragment);
        } else if (data.op === 'value' && typeof data.value === 'string' && data.value.length <= maxText) {
          nodes.forEach(el => { if (['input','select','textarea','output'].includes(el.localName)) el.value = data.value; });
        } else if (data.op === 'checked' && typeof data.value === 'boolean') {
          nodes.forEach(el => { if (el.localName === 'input') el.checked = data.value; });
        } else if (data.op === 'show' && typeof data.value === 'boolean') {
          nodes.forEach(el => { el.hidden = !data.value; });
        }
        placeLibraryImage();
        workflow?.changed();
        let contentLength = root.textContent.length;
        for (const control of root.querySelectorAll('input,select,textarea,output')) contentLength += control.value.length;
        if (contentLength > 3 * maxText || root.querySelectorAll('*').length > 1500) throw new Error('Canvas markup is too large.');
      }
      if (data.kind === 'save' && Number.isSafeInteger(data.id) && data.id > 0 && typeof data.gesture === 'string') {
        const expires = issued.get(data.gesture)?.expires;
        if (expires) issued.delete(data.gesture);
        if (!canSaveState || !expires || expires < Date.now() || pending.size || typeof data.json !== 'string' || data.json.length > stateLimit) {
          reply('saved',{id:data.id,error:'Save must follow an app interaction and fit in the canvas data limit.'});
          return;
        }
        pending.add(data.id);
        send('save',{id:data.id,json:data.json});
      }
      if (data.kind === 'image_rpc' && Number.isSafeInteger(data.id) && data.id > 0) {
        let error = '';
        if (imageMode === 'unavailable') error = 'Image generation is not enabled in this app.';
        else if (imagePending.size >= 6 || imagePending.has(data.id)) error = 'Wait for the current image request.';
        else if (!['generate','edit','list','status','show','selections','select','undo'].includes(data.action)) error = 'Unknown image action.';
        else if (['status','show'].includes(data.action) && !imageId.test(data.generationId || '')) error = 'Choose an image from this app.';
        if (!error && data.action === 'list' && data.before !== undefined && !imageId.test(data.before)) error = 'Choose an image from this app history.';
        if (!error && data.action === 'edit') {
          if (!imageEditing) error = 'The owner has not enabled image editing for this app version.';
          else if (typeof data.options?.source !== 'string' || !imageId.test(data.options.source) && data.options.source !== imageReference?.id) error = 'Choose a saved image from this app or its approved attached photo.';
        }
        if (!error && ['select','undo'].includes(data.action) && (!imageAreas.has(data.area) || data.generationId !== null && !imageId.test(data.generationId || '') || data.action === 'undo' && (data.generationId !== null || Object.hasOwn(data.options || {},'automatic')))) error = 'Choose a declared image area and a saved image.';
        if (!error && ['generate','edit','select','undo'].includes(data.action)) {
          if (Object.hasOwn(data.options || {},'automatic')) {
            if (!automaticImage(data.options.automatic)) error = 'Automatic images need an allowed trigger and a stable event key.';
            else if (!imageAutomatic.triggers.includes(data.options.automatic.trigger)) error = 'The owner has not enabled this automatic image trigger for this app version.';
          } else {
            const activation = issued.get(data.gesture);issued.delete(data.gesture);
            if (activation?.type !== 'click' || activation.expires < Date.now()) error = ['select','undo'].includes(data.action) ? 'Use a button to change an image choice.' : 'Use a button to generate an image.';
          }
          if (!error && ['generate','edit'].includes(data.action) && (!data.options || typeof data.options.prompt !== 'string' || data.options.prompt.trim().length < 3 || data.options.prompt.length > 4000)) error = 'Choose an image prompt.';
        }
        if (error) {reply('image_result',{id:data.id,error});return;}
        imagePending.set(data.id,{action:data.action,selector:data.selector,generationId:data.generationId});pending.add(data.id);
        if (imageMode === 'sample') sampleImage(data);
        else {
          const request = {id:data.id,action:data.action,options:data.options,generationId:data.generationId,before:data.before,area:data.area};
          if (['generate','edit','select','undo'].includes(data.action) && !imagesReady) startupImages.set(data.id,request);
          else send('image_rpc',request);
        }
      }
      if (data.kind === 'open_email' && email?.status === 'ready' && typeof data.gesture === 'string') {
        const expires = issued.get(data.gesture)?.expires;
        if (expires) issued.delete(data.gesture);
        if (expires >= Date.now() && email.rows.some(row => row.id === data.id)) send('open_email',{id:data.id});
      }
      if (data.kind === 'open_source' && clickable.has(data.command) && openableSources?.[data.command]?.includes(data.id) &&
        sources?.[data.command]?.status === 'ready' && typeof data.gesture === 'string') {
        const activation = issued.get(data.gesture);
        if (activation) issued.delete(data.gesture);
        if (activation?.type === 'click' && activation.expires >= Date.now() &&
          sources[data.command].rows.some(row => row.id === data.id)) send('open_source',{command:data.command,id:data.id});
      }
    }

    try {
      const style = document.createElement('style');
      style.nonce = nonce;
      style.textContent = artifact.css;
      document.head.append(style);
      root.append(markup(artifact.html));
      placeLibraryImage();

      for (const node of root.querySelectorAll('[data-canvas-image-slot]')) {
        const name = node.dataset.canvasImageSlot;
        if (!['div','section'].includes(node.localName) || !/^[a-z][a-z0-9_-]{0,39}$/.test(name || '') || imageAreas.has(name) || imageAreas.size >= 4 || node.parentElement?.closest('[data-canvas-image-slot]') || node.hasAttribute('data-canvas-library-image') || node.children.length || node.textContent.trim()) throw new Error('Invalid image areas.');
        imageAreas.set(name,node);
      }
      // Load the generated source separately so it cannot change the syntax of the trusted runtime.
      appUrl = URL.createObjectURL(new Blob(['"use strict";\n',artifact.js],{type:'text/javascript'}));
      const workerSource = '(' + workerBootstrap.toString() + ')(' + JSON.stringify(workerKey) + ',' +
        JSON.stringify(JSON.stringify(state)) + ',' + JSON.stringify(appUrl) + ',' + maxText + ',' + stateLimit + ',' +
        JSON.stringify(JSON.stringify(email ?? null)) + ',' + JSON.stringify(JSON.stringify(gmail ?? null)) + ',' +
        JSON.stringify(canSaveState === true) + ',' + JSON.stringify(JSON.stringify(sources ?? {})) + ',' +
        JSON.stringify(JSON.stringify(openableSources ?? {})) + ','+JSON.stringify(Boolean(workflow))+','+JSON.stringify(imageMode)+','+
        JSON.stringify(JSON.stringify({...imageAutomatic,edit_enabled:imageEditing,reference:imageReference,areas:[...imageAreas.keys()]}))+');';
      workerUrl = URL.createObjectURL(new Blob([workerSource],{type:'text/javascript'}));
      try { worker = new Worker(workerUrl); }
      catch (_error) { fault('worker_start'); return; }
      worker.addEventListener('message',event => {
        try { handleWorker(event); } catch (_error) { fault('render'); }
      });
      worker.addEventListener('error',event => { event.preventDefault(); fault(started ? 'source_runtime' : 'worker_start'); });
      worker.addEventListener('messageerror',() => fault('render'));
      document.addEventListener('visibilitychange',() => { heartbeat = Date.now(); });
      window.addEventListener('pagehide',releaseUrls,{once:true});
      monitor = setInterval(() => { if (!document.hidden && Date.now() - heartbeat > 3500) fault('unresponsive'); },1000);
      root.addEventListener('submit',event => event.preventDefault());
      for (const type of events) {
        root.addEventListener(type,event => {
          if (!healthy || !started || !event.isTrusted || !(event.target instanceof Element)) return;
          workflow?.record(event.target,type);
          dispatchControl(event.target,type);
        });
      }
      addEventListener('message',event => {
        if (event.source !== parent || event.origin !== parentOrigin || event.data?.channel !== channel || event.data?.nonce !== nonce) return;
        const {id,kind,value,error} = event.data;
        if (kind === 'saved' && pending.delete(id)) {workflow?.saved(value,error);reply('saved',{id,value,error});}
        if (kind === 'image_result') finishImage(id,value,error,event.data.pixels);
        if (kind === 'image_selection' && imageMode === 'live') selectedImage(event.data.area,event.data.pixels,event.data.message);
        if (kind === 'workflow_run' && payload.workflowMode==='check') void workflow?.run(event.data);
        if (kind === 'workflow_record_stop' && payload.workflowMode==='record') send('workflow_record',{steps:workflow?.stopRecord()??[]});
      });
    } catch (_error) {
      fault('render');
    }
    function dispatchControl(target,type) {
      for(const [id,activation] of issued)if(activation.expires<Date.now())issued.delete(id);
      const gesture=crypto.randomUUID?.()||Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
      issued.set(gesture,{expires:Date.now()+1500,type});if(issued.size>50)issued.delete(issued.keys().next().value);
      const ids=[];
      for(const [id,entry] of listeners){
        if(entry.event!==type)continue;
        const el=target.closest(entry.selector);if(!el||!root.contains(el))continue;
        ids.push(id);reply('event',{id,gesture,event:{value:String(el.value??'').slice(0,maxText),checked:Boolean(el.checked),id:el.id,dataset:{...el.dataset}}});
      }
      return {gesture,ids};
    }
  }

  // This function is the only code prepended to generated worker source.
  function workerRuntime(key,initialState,appUrl,maxText,stateLimit,emailSource,gmailSource,canSaveState,sourceData,sourceControls,workflowEnabled,imageMode,imageAutomaticJson) {
    'use strict';
    let state = JSON.parse(initialState);
    const email = JSON.parse(emailSource);
    const gmail = JSON.parse(gmailSource);
    const records = JSON.parse(sourceData);
    const openable = JSON.parse(sourceControls);
    const post = postMessage.bind(self);
    const loadApp = importScripts.bind(self);
    const clone = structuredClone;
    const encode = JSON.stringify;
    const encoder = new TextEncoder();
    const utf8 = encoder.encode.bind(encoder);
    const events = new Set(['click','input','change']);
    const callbacks = new Map();
    const saves = new Map();
    const imageRequests = new Map();
    const imagePolicy = JSON.parse(imageAutomaticJson);
    const automaticImages = Object.freeze({triggers:Object.freeze(imagePolicy.triggers),timer_interval_seconds:imagePolicy.timer_interval_seconds});
    let nextId = 0;
    let gesture = '';
    const clock = performance.now.bind(performance);
    const stopWorker = close.bind(self);
    let windowStart = clock();
    let messages = 0;
    let stopped = false;
    const send = (kind,data = {}) => {
      if (stopped) return;
      const now = clock();
      if (now - windowStart > 1000) {
        messages = 0;
        windowStart = now;
      }
      if (++messages > 180) {
        stopped = true;
        post({key,kind:'error',reason:'render'});
        stopWorker();
        return;
      }
      post({key,kind,...data});
    };

    // Restrict ambient capabilities in addition to the inherited worker CSP.
    for (const name of ['fetch','XMLHttpRequest','WebSocket','EventSource','WebTransport','Worker','SharedWorker','BroadcastChannel','importScripts','postMessage','indexedDB','caches']) {
      const disabled = {value:undefined,writable:false,configurable:false};
      for (let target = self; target; target = Object.getPrototypeOf(target)) {
        if (target !== self && !Object.hasOwn(target,name)) continue;
        try { Object.defineProperty(target,name,disabled); } catch (_error) {}
      }
    }
    addEventListener('error',() => send('error',{reason:'source_runtime'}));
    addEventListener('unhandledrejection',() => send('error',{reason:'source_runtime'}));
    addEventListener('message',event => {
      const data = event.data;
      if (data?.key !== key) return;
      if (data.kind === 'event') {
        gesture = data.gesture;
        try {
          const result = callbacks.get(data.id)?.(data.event);
          if(workflowEnabled)Promise.resolve(result).then(()=>send('event_done',{gesture:data.gesture,id:data.id}),()=>send('error',{reason:'source_runtime'}));
          else if(result?.catch)result.catch(()=>send('error',{reason:'source_runtime'}));
        } catch (_error) {
          send('error',{reason:'source_runtime'});
        } finally {
          gesture = '';
        }
      }
      if (data.kind === 'saved') {
        const pending = saves.get(data.id);
        if (!pending) return;
        saves.delete(data.id);
        if (data.error) pending.reject(new Error(data.error));
        else {
          state = data.value;
          pending.resolve(clone(state));
        }
      }
      if (data.kind === 'image_result') {
        const pending = imageRequests.get(data.id);if (!pending) return;imageRequests.delete(data.id);
        if (data.error) pending.reject(new Error(data.error));else pending.resolve(clone(data.value));
      }
    });

    const validSelector = selector => typeof selector === 'string' && selector.length > 0 && selector.length <= 200;
    const render = (op,type) => (selector,value) => {
      if (!validSelector(selector) || typeof value !== type || (type === 'string' && value.length > maxText)) {
        throw new TypeError('Invalid canvas render.');
      }
      send('render',{op,selector,value});
    };
    const ui = Object.freeze({
      on(selector,event,callback) {
        if (!validSelector(selector) || typeof event !== 'string' || event.length > 6 || !events.has(event) ||
          typeof callback !== 'function' || callbacks.size >= 120) throw new TypeError('Invalid canvas event handler.');
        const id = ++nextId;
        callbacks.set(id,callback);
        send('on',{selector,event,id});
      },
      text:render('text','string'), html:render('html','string'), value:render('value','string'),
      checked:render('checked','boolean'), show:render('show','boolean')
    });
    const data = Object.freeze({
      get:() => clone(state),
      save(next) {
        if (!canSaveState) return Promise.reject(new Error('App data is read-only for this Canvas.'));
        if (!gesture || !next || typeof next !== 'object' || Array.isArray(next)) return Promise.reject(new Error('Use a canvas interaction to save a data object.'));
        return new Promise((resolve,reject) => {
          const id = ++nextId;
          const json = encode(next);
          if (typeof json !== 'string' || json.length > stateLimit || utf8(json).byteLength > stateLimit) {
            reject(new Error('App data is limited to 64 KiB.'));
            return;
          }
          send('save',{id,json,gesture});
          saves.set(id,{resolve,reject});
          gesture = '';
        });
      }
    });
    setInterval(() => send('heartbeat'),700);
    const imageRequest = (action,fields = {}) => {
      if (!['live','sample'].includes(imageMode)) return Promise.reject(new Error('Image generation is not enabled in this app.'));
      if (imageRequests.size >= 6) return Promise.reject(new Error('Wait for the current image request.'));
      const creating = ['generate','edit','select','undo'].includes(action);
      if (action === 'edit' && imagePolicy.edit_enabled !== true) return Promise.reject(new Error('The owner has not enabled image editing for this app version.'));
      const automatic = creating && Object.hasOwn(fields.options || {},'automatic');
      if (automatic) {
        const value = fields.options.automatic;
        if (!value || typeof value !== 'object' || Array.isArray(value) || Object.keys(value).some(key => !['trigger','key'].includes(key))
          || !['startup','event','timer'].includes(value.trigger) || typeof value.key !== 'string'
          || !/^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$/.test(value.key)) return Promise.reject(new Error('Automatic images need an allowed trigger and a stable event key.'));
        if (!automaticImages.triggers.includes(value.trigger)) return Promise.reject(new Error('The owner has not enabled this automatic image trigger for this app version.'));
      }
      if (creating && !automatic && !gesture) return Promise.reject(new Error(['select','undo'].includes(action) ? 'Use a button to change an image choice.' : 'Use a button to generate an image.'));
      const activation = gesture;if (creating && !automatic) gesture = '';
      return new Promise((resolve,reject) => {const id = ++nextId;imageRequests.set(id,{resolve,reject});send('image_rpc',{id,action,...fields,gesture:activation});});
    };
    const images = Object.freeze({available:['live','sample'].includes(imageMode),mode:imageMode,automatic:automaticImages,
      areas:Object.freeze(imagePolicy.areas || []),selections:() => imageRequest('selections'),
      select:(area,id,options = {}) => imageRequest('select',{area,generationId:id,options}),undo:(area,options = {}) => imageRequest('undo',{area,generationId:null,options}),
      canEdit:imagePolicy.edit_enabled === true,reference:imagePolicy.reference ? Object.freeze(imagePolicy.reference) : null,
      generate:options => imageRequest('generate',{options}),edit:options => imageRequest('edit',{options}),
      list:(options = {}) => options && typeof options === 'object' && !Array.isArray(options)
        && Object.keys(options).every(key => key === 'before') && (options.before === undefined || typeof options.before === 'string')
        ? imageRequest('list',{before:options.before}) : Promise.reject(new Error('Choose an image from this app history.')),
      status:id => imageRequest('status',{generationId:id}),
      show:(selector,id) => validSelector(selector) ? imageRequest('show',{selector,generationId:id}) : Promise.reject(new Error('Choose an image container.'))});
    Object.defineProperties(self,{CanvasUI:{value:ui},CanvasData:{value:data},CanvasImages:{value:images}});
    const sources = {};
    if (email) {
      sources.email = Object.freeze({
        get:() => clone(email),
        open(id) {
          if (!gesture || typeof id !== 'string' || !email.rows.some(row => row.id === id)) return false;
          send('open_email',{id,gesture});
          gesture = '';
          return true;
        }
      });
    }
    if (gmail) sources.gmail = Object.freeze({get:() => clone(gmail)});
    for (const command of ['music','calendar','products','publicProducts','publicEvents','publicBooking','publicCampaigns','publicRewards','publicMedia']) {
      if (!Object.hasOwn(records,command)) continue;
      const source = records[command];
      const api = {get:() => clone(source)};
      if (command.startsWith('public') && Object.hasOwn(openable,command)) {
        api.open = id => {
          if (!gesture || typeof id !== 'string' || !openable[command].includes(id)) return false;
          send('open_source',{command,id,gesture});
          gesture = '';
          return true;
        };
      }
      sources[command] = Object.freeze(api);
    }
    if (Object.keys(sources).length) Object.defineProperty(self,'CanvasSources',{value:Object.freeze(sources)});
    Object.defineProperty(URL,'createObjectURL',{value:undefined});
    try { loadApp(appUrl); }
    catch (error) {
      send('error',{reason:error?.name === 'SyntaxError' ? 'source_syntax' : 'source_startup'});
      stopWorker();
      return;
    }
    send('ready');
  }

  function createDocument(payload,capture) {
    const nonce = payload.nonce;
    const libraryImage = normalizeLibraryImage(payload.libraryImage);
    const csp = "default-src 'none'; script-src 'nonce-" + nonce + "' blob:; style-src 'nonce-" + nonce +
      "'; worker-src blob:; connect-src 'none'; form-action 'none'; base-uri 'none'; object-src 'none'" +
      (libraryImage || ['live','sample'].includes(payload.images?.mode) ? '; img-src data:' : '');
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
      '<meta http-equiv="Content-Security-Policy" content="' + csp + '">' +
      '<style nonce="' + nonce + '">:root{color-scheme:light;font:16px system-ui,sans-serif}body{margin:' + (payload.fullPage === true ? '0' : '1rem') + '}[hidden]{display:none!important}.vp3-canvas-library-image,.vp3-canvas-generated-image{display:block;max-width:100%;max-height:65vh;object-fit:contain;margin:0 auto 1rem}div[data-canvas-generated-image]>p{font:14px system-ui,sans-serif;line-height:1.4}.vp3-canvas-generated-image[src^="data:"]{min-width:80px;min-height:80px}</style>' +
      '</head><body><main id="app"></main><script nonce="' + nonce + '">(' + hostRuntime.toString() + ')(' +
      scriptData({...payload,libraryImage}) + ',' + workerRuntime.toString() + (capture ? ',' + capture.toString() : ',null') +
      (window.VP3CanvasWorkflowRuntimeV1?.createHost ? ','+window.VP3CanvasWorkflowRuntimeV1.createHost.toString() : '') +
      ');<\/script></body></html>';
  }

  window.VP3CanvasRuntimeV1 = Object.freeze({channel,stateLimit,maxText,token,createDocument,sourceKeys,
    publicSourceKeys,normalizeSource,unavailableSource});
})();
