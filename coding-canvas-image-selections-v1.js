(() => {
  'use strict';
  const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
  const hash = /^[a-f0-9]{64}$/,name = /^[a-z][a-z0-9_-]{0,39}$/;
  function create({context,call,current,reply,report}) {
    const key = 'vp3.canvas.image-choice.v1:' + [context.owner,context.agent,context.canvasId,context.revision,context.sourceHash,context.permission].join(':');
    let view = null,pending = null,writing = false,started = false,syncing = false,timer = 0,epoch = 0,closed = false;
    const displayed = new Map();
    try {const saved = JSON.parse(sessionStorage.getItem(key));if (uuid.test(saved?.request_id || '') && hash.test(saved?.expected_selection || '') && name.test(saved?.area || '') && ['select','undo'].includes(saved?.operation) && (saved.generation_id === null || uuid.test(saved.generation_id))) pending = saved;} catch {}
    const keep = value => {pending = value;try {if (value) sessionStorage.setItem(key,JSON.stringify(value));else sessionStorage.removeItem(key);} catch {}};
    function clean(value) {
      if (!hash.test(value?.revision_token || '') || !Array.isArray(value.areas) || value.areas.length > 4 || new Set(value.areas.map(a => a?.name)).size !== value.areas.length
        || value.areas.some(a => !name.test(a?.name || '') || typeof a.label !== 'string' || a.label.length > 160 || typeof a.title !== 'string' || typeof a.previous_title !== 'string'
          || ![a.image_id,a.previous_image_id].every(id => id === null || uuid.test(id)) || ['available','has_selection','can_undo'].some(k => typeof a[k] !== 'boolean')
          || a.available !== (a.image_id !== null) || a.can_undo !== (a.previous_image_id !== null))) throw new Error('The saved image areas could not be verified.');
      view = {revision_token:value.revision_token,areas:value.areas.map(a => ({name:a.name,label:a.label,image_id:a.image_id,title:a.title.slice(0,190),available:a.available,has_selection:a.has_selection,
        can_undo:a.can_undo,previous_image_id:a.previous_image_id,previous_title:a.previous_title.slice(0,190)})),...(typeof value.applied === 'boolean' ? {applied:value.applied,duplicate:value.duplicate === true} : {})};
      return view;
    }
    const read = async () => clean((await call('image_selections')).image_selections);
    async function paint(snapshot) {
      const version = ++epoch;
      for (const area of snapshot.areas) {
        if (closed || !current() || version !== epoch) return;
        const signature = snapshot.revision_token + ':' + area.image_id + ':' + area.has_selection;
        if (displayed.get(area.name) === signature) continue;
        if (!area.available) {
          reply({kind:'image_selection',area:area.name,pixels:null,message:area.has_selection ? 'Saved image unavailable. Choose another image in Images.' : ''});displayed.set(area.name,signature);continue;
        }
        try {
          const result = await call('image_selection_pixels',{expected_selection:snapshot.revision_token,area:area.name}),pixels = result.image_pixels;
          if (closed || !current() || version !== epoch) return;
          if (pixels?.area !== area.name || pixels.revision_token !== snapshot.revision_token || pixels.id !== area.image_id || typeof pixels.title !== 'string'
            || typeof pixels.data !== 'string' || pixels.data.length > 34952558 || !/^data:image\/png;base64,[a-z0-9+/]+={0,2}$/i.test(pixels.data)) throw new Error('The selected image could not be verified.');
          reply({kind:'image_selection',area:area.name,pixels:{id:pixels.id,title:pixels.title.slice(0,190),data:pixels.data},message:''});displayed.set(area.name,signature);
        } catch (error) {
          if (!current() || version !== epoch) return;
          if ([401,403,404,409,419].includes(error.status)) {reply({kind:'image_selection',area:area.name,pixels:null,message:'This saved image is unavailable. Reopen Images to review it.'});displayed.delete(area.name);}
          report(error.message);
        }
      }
    }
    async function sync() {
      if (closed || !current() || document.hidden || syncing) return;
      syncing = true;
      try {await paint(await read());}
      catch (error) {if (current()) {if ([401,403,404,409,419].includes(error.status)) {epoch++;for (const area of view?.areas || []) reply({kind:'image_selection',area:area.name,pixels:null,message:'Image access changed. Reopen this app.'});displayed.clear();}report(error.message);}}
      finally {syncing = false;}
    }
    async function write(area,id,options = {},operation = 'select',recover = false) {
      if (writing) throw new Error('Wait for the current image choice.');
      if (!name.test(area || '') || id !== null && !uuid.test(id || '') || !options || typeof options !== 'object' || Array.isArray(options)
        || Object.keys(options).some(k => !['automatic','expected_revision'].includes(k)) || options.expected_revision !== undefined && !hash.test(options.expected_revision)) throw new Error('Choose a saved image and an image area.');
      const automatic = options.automatic;
      if (automatic !== undefined && (operation !== 'select' || !automatic || typeof automatic !== 'object' || Array.isArray(automatic) || Object.keys(automatic).some(k => !['trigger','key'].includes(k))
        || !context.automaticTriggers.includes(automatic.trigger) || typeof automatic.key !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$/.test(automatic.key))) throw new Error('The owner has not enabled this automatic image selection trigger.');
      writing = true;
      try {
        const choice = {area,operation,generation_id:id,...(automatic ? {automatic:{trigger:automatic.trigger,key:automatic.key}} : {})};
        if (pending && !recover && JSON.stringify(choice) !== JSON.stringify(pending.choice)) throw new Error('Recover the previous image choice before selecting another image.');
        if (!pending) {const currentView = view || await read();keep({request_id:crypto.randomUUID(),expected_selection:options.expected_revision || currentView.revision_token,...choice,choice});}
        const request = {...pending};delete request.choice;
        try {const saved = clean((await call('image_selection_save',request)).image_selections);keep(null);void paint(saved);return saved;}
        catch (error) {if (error.status && error.status < 500) keep(null);throw error;}
      } finally {writing = false;}
    }
    const visibility = () => {if (started && !document.hidden) void sync();};document.addEventListener('visibilitychange',visibility);
    return Object.freeze({read,select:(area,id,options) => write(area,id,options),undo:(area,options) => write(area,null,options,'undo'),
      pending:() => !!pending,recover:() => pending ? write(pending.area,pending.generation_id,{},pending.operation,true) : Promise.reject(new Error('There is no uncertain image choice.')),
      start:() => {if (started || !context.hasAreas) return;started = true;void sync();timer = setInterval(() => void sync(),5000);},
      close:() => {closed = true;epoch++;clearInterval(timer);displayed.clear();document.removeEventListener('visibilitychange',visibility);}});
  }
  function hasAreas(html) {
    if (typeof html !== 'string' || html.length > 24000) return false;
    // Parse inert markup only; this template is never attached or executed.
    const template = document.createElement('template');template.innerHTML = html;
    return !!template.content.querySelector('div[data-canvas-image-slot],section[data-canvas-image-slot]');
  }
  window.VP3CanvasImageSelectionsV1 = Object.freeze({create,hasAreas});
})();
