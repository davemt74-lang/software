// Local read-only viewer. The enclosing QA tool seals and validates the data.
// No bridge, network, persistence, image capture, device controls or room writes.
(() => {
  'use strict';
  const root = document.getElementById('review');
  if (!root) return;
  let report;
  try { report = JSON.parse(document.getElementById('snapshot').textContent); } catch { report = null; }

  const array = v => Array.isArray(v) ? v : [];
  const runs = array(report?.runs);
  const methods = {simple:'Simple fit', refine:'VP3 + Unsplat', hints:'VP3 + Unsplat + Tracky hints'};
  const poses = {B1:'B1 · Known', B2:'B2 · Estimated'};
  const scenes = {base:'Original room', changed:'Moved furniture', hidden:'Covered monitor'};
  const states = {passed:'Passed', failed:'Failed', inconclusive:'Inconclusive', unsupported:'Unavailable'};
  const names = {desk:'Desk', monitorLeft:'Left monitor', monitorRight:'Right monitor',
    chair:'Desk chair', coffeeTable:'Coffee table'};
  const valid = Number.isFinite;
  const cm = n => valid(n) ? (100*n).toFixed(1)+' cm' : '—';
  const deg = n => valid(n) ? n.toFixed(1)+'°' : '—';
  const percent = n => valid(n) ? (n*100).toFixed(1)+'%' : '—';
  const seconds = n => valid(n) ? (n/1000).toFixed(2)+' s' : '—';
  const maximum = values => array(values).length && values.every(valid) ? Math.max(...values) : null;
  const state = record => Object.hasOwn(states, record?.status) ? record.status : 'unsupported';
  const name = key => Object.hasOwn(names, key) ? names[key] :
    typeof key === 'string' ? key.replaceAll('_',' ').replace(/([a-z])([A-Z])/g,'$1 $2') : 'Unknown';
  const list = ids => array(ids).map(name).join(', ') || 'None reported';
  const find = method => runs.find(run => run?.pose === pose.value && run.method === method);

  function add(parent, tag, text, cls, id) {
    const node = document.createElement(tag);
    if (id) node.id = id;
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    parent.append(node);
    return node;
  }
  function icon(parent, d) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', d);
    svg.append(path);
    parent.append(svg);
  }
  function chooser(id, label, options, initial) {
    const wrap = add(filters,'label');
    add(wrap,'span',label);
    const field = add(wrap,'select',null,null,id);
    for (const [key,text] of Object.entries(options)) field.add(new Option(text,key));
    field.value = initial;
    field.addEventListener('change', draw);
    return field;
  }
  function action(id, title, d) {
    const button = add(actions,'button',null,null,id);
    button.type = 'button';
    icon(button,d);
    add(button,'span',title);
    return button;
  }
  function badge(parent, record, id) {
    const key = state(record);
    return add(parent,'span',states[key],'badge '+key,id);
  }
  function picture(parent, title, src, alt, label) {
    const figure = add(parent,'figure');
    const cap = add(figure,'figcaption');
    add(cap,'strong',title);
    if (label) add(cap,'span',label);
    const box = add(figure,'div',null,'plate');
    // Reject links, vectors and other MIME types even when embedded in the report.
    if (typeof src === 'string' && src.length < 6000000 &&
        src.startsWith('data:image/png;base64,iVBORw0KGgo') &&
        !/[^A-Za-z0-9+/=]/.test(src.slice(22))) {
      const img = add(box,'img');
      img.alt = alt;
      img.onerror = () => { box.textContent = 'Image unavailable'; };
      img.src = src;
    } else box.textContent = 'No image for this result';
  }
  function metric(parent, title, value, note, alert = false) {
    const cell = add(parent,'div',null,alert ? 'metric attention' : 'metric');
    add(cell,'span',title);
    add(cell,'b',value);
    add(cell,'small',note);
  }
  function row(parent, title, value) {
    const line = add(parent,'div',null,'line');
    add(line,'span',title);
    add(line,'strong',value);
  }
  function explain(reason) {
    if (typeof reason !== 'string') return 'Unspecified check';
    const [key, item] = reason.split(':');
    const messages = {silhouette:'Low silhouette overlap',missing_required:'Required object missing',
      hidden_not_unknown:'Covered monitor needs an unknown result',incomplete_shell:'Incomplete room dimensions',
      camera_error:'Camera error above limit',shell_dimension:'Room error above limit',
      unverified_anchors:'Room anchors unverified',anchor_drift:'Room anchor drift',
      reversed_monitors:'Monitor order reversed',horizontal_error:'Position error',
      insufficient_support:'Too few views',invented_instance:'Unverified extra object',
      method_unavailable:'This method was unavailable',missing_camera:'Camera pose missing'};
    const text = Object.hasOwn(messages,key) ? messages[key] : name(key);
    return item ? text+' · '+name(item) : text;
  }

  root.replaceChildren();
  const header = add(root,'header');
  const brand = add(header,'div',null,'brand');
  icon(brand,'M12 2 22 7.5v10L12 23 2 17.5v-10ZM2 7.5 12 13l10-5.5M12 13v10M7 4.8l10 5.5v10M17 4.8 7 10.3v10M2 12.5 12 18l10-5.5');
  add(brand,'b','VP3');
  add(brand,'span','Studio 01');
  const lock = add(header,'div',null,'local');
  icon(lock,'M5 10h14v11H5ZM8 10V7a4 4 0 0 1 8 0v3M12 14v3');
  add(lock,'span','Local review');
  const intro = add(root,'div',null,'intro');
  const heading = add(intro,'div');
  add(heading,'h1','Room reconstruction');
  add(heading,'p','Synthetic room · Raw results before owner edits');
  const verdict = add(intro,'div',null,'outcome');
  verdict.setAttribute('aria-live','polite');
  const filters = add(root,'div',null,'filters');
  const pose = chooser('pose','Camera poses',poses,'B2');
  const method = chooser('method','Method',methods,'refine');
  const scene = chooser('scene','Layout',scenes,'base');
  const content = add(root,'section');
  const actions = add(root,'div',null,'actions');
  const keep = action('keep','Keep reference','M20 6 9 17l-5-5');
  const accept = action('accept','Accept preview','M5 12h14M12 5l7 7-7 7');
  const request = action('request','Request another view','M3 5h18v14H3ZM6 15l4-5 4 4 2-2 3 3M16 8h.01');
  const inspect = action('inspect','Inspect results','M16 16l5 5M18 10.5A7.5 7.5 0 1 1 3 10.5a7.5 7.5 0 0 1 15 0');
  const reply = add(root,'div',null,'reply','decision');
  reply.setAttribute('role','status');
  const details = add(root,'section',null,'details','inspection');
  inspect.setAttribute('aria-controls','inspection');
  const footer = add(root,'footer');
  add(footer,'span','Read only · The saved room stays unchanged.');
  add(footer,'span','Revision '+(typeof report?.revision === 'string' ? report.revision.slice(0,16) : 'unavailable'));

  function draw() {
    const run = find(method.value);
    const data = run?.cases?.[scene.value];
    const grade = data?.grade;
    const trial = run?.summary;
    const fit = data?.fit;
    const shell = array(fit?.shell);
    const roomError = maximum(grade?.shell?.dimensionErrorM);
    const camera = maximum(grade?.cameras?.positionM);
    const unknown = array(grade?.unknown || fit?.unknown);
    const missing = array(grade?.missing);
    const usable = !!fit && !!grade;
    // A selection is strictly local to this inspection. Never issue a room grant.
    accept.disabled = !usable || run?.decision !== 'review' || state(trial) !== 'passed' ||
      !Object.keys(scenes).every(key => state(run?.cases?.[key]?.grade) === 'passed');
    accept.title = accept.disabled ? 'All layouts and comparison checks must pass first.' :
      'Mark a preferred preview in this window only.';
    accept.setAttribute('aria-pressed','false');
    content.replaceChildren();
    verdict.replaceChildren();
    reply.replaceChildren();
    details.replaceChildren();
    details.hidden = true;
    inspect.setAttribute('aria-expanded','false');
    add(verdict,'span','Entire trial');
    badge(verdict,trial,'verdict');
    const viewer = add(content,'div',null,'viewer');
    picture(viewer,'Reference',data?.reference,'Source view of the synthetic room','Reserved view 01');
    picture(viewer,'Candidate overlay',data?.overlay,'Silhouette agreement and differences against the source',
      data?.blender ? 'Blender checked' : 'Geometry comparison');
    const summary = add(content,'div',null,'summary');
    const legends = add(summary,'div',null,'legends');
    for (const [cls,word] of [['match','Overlap'],['omitted','Missing'],['extra','Extra']]) {
      const marker = add(legends,'span',null,cls);
      add(marker,'i');
      add(marker,'span',word);
    }
    const result = add(summary,'div',null,'outcome');
    add(result,'span','This layout');
    badge(result,grade,'layout-result');
    const stats = add(content,'div',null,'stats');
    metric(stats,'Lowest overlap',percent(grade?.minIoU),'All scored views · 80% min',
      valid(grade?.minIoU) && grade.minIoU < .8);
    metric(stats,'Room error',cm(roomError),'Largest dimension · 5 cm max',roomError > .05);
    metric(stats,'Camera error',cm(camera),'Worst position · 10 cm max',camera > .1);
    metric(stats,'Desk shift error',cm(trial?.signedChangeErrorM),'Signed move · 5 cm max',trial?.signedChangeErrorM > .05);
    const notes = add(content,'div',null,'notes');
    add(notes,'b','Unknown');
    add(notes,'span',usable ? list(unknown) : 'No fit available');
    if (missing.length) {
      add(notes,'b','Missing');
      add(notes,'span',list(missing));
    }
    const reason = array(grade?.reasons)[0];
    if (reason) add(notes,'span',explain(reason),'why');
    keep.onclick = () => {
      accept.setAttribute('aria-pressed','false');
      reply.textContent = 'Reference kept for this review. No changes were sent or saved.';
    };
    accept.onclick = () => {
      if(accept.disabled)return;
      accept.setAttribute('aria-pressed','true');
      reply.textContent = 'Preview selected for this review only. The saved layout is unchanged.';
    };
    request.onclick = () => {
      const objects = [...new Set([...missing,...unknown])];
      reply.textContent = 'Suggested next view · '+(objects.length ? 'Show '+list(objects)+' from a clear second angle.' :
        'Show the desk and the floor edges from another angle.')+' This is a local note. No camera or message was started.';
    };
    const title = add(details,'h2','Method comparison');
    title.tabIndex = -1;
    add(details,'p',poses[pose.value]+' · '+scenes[scene.value]+' · Lower errors and higher overlap are better.');
    const cards = add(details,'div',null,'cards');
    for (const [key,label] of Object.entries(methods)) {
      const mode = find(key);
      const rec = mode?.cases?.[scene.value];
      const card = add(cards,'article',null,key === method.value ? 'active' : '');
      add(card,'h3',label);
      const outcome = add(card,'div',null,'line');
      add(outcome,'span','Trial');
      badge(outcome,mode?.summary);
      row(card,'Lowest overlap',percent(rec?.grade?.minIoU));
      row(card,'Room error',cm(maximum(rec?.grade?.shell?.dimensionErrorM)));
      row(card,'Desk shift error',cm(mode?.summary?.signedChangeErrorM));
      row(card,'Elapsed',seconds(rec?.elapsedMs));
    }
    const groups = add(details,'div',null,'groups');
    const geometry = add(groups,'article');
    add(geometry,'h3','Room and cameras');
    ['Width','Height','Depth'].forEach((dimension,i) => {
      row(geometry,dimension,valid(shell[i]) ? shell[i].toFixed(3)+' m' : 'Unknown');
    });
    row(geometry,'Worst rotation error',deg(maximum(grade?.cameras?.angleDeg)));
    row(geometry,'Worst anchor error',cm(maximum(grade?.shell?.anchorErrorM)));
    const changes = add(groups,'article');
    add(changes,'h3','Original vs moved');
    row(changes,'Desk shift error',cm(trial?.signedChangeErrorM));
    row(changes,'Table drift',cm(trial?.fixedDriftM));
    row(changes,'Monitor lift error',cm(trial?.riseErrorM));
    row(changes,'Chair turn error',deg(trial?.turnErrorDeg));
    const objects = add(groups,'article');
    add(objects,'h3','Lowest overlap per item');
    const scores = new Map();
    for (const view of array(grade?.views)) {
      if (view?.scored && valid(view.iou)) scores.set(view.id,Math.min(scores.get(view.id) ?? 1,view.iou));
    }
    for (const [id,value] of scores) row(objects,name(id),percent(value));
    if (!scores.size) add(objects,'p','No eligible views');
    add(details,'h3','Review notes');
    add(details,'p','The overlap test uses reserved views where the target is unclipped, at least 75% visible and covers at least 64 visible pixels. Every eligible view must reach 80%.');
    add(details,'p','VP3 fits the geometry from synthetic images. The two detailed runs adapt the Unsplat workflow and use its Blender exporter. Tracky hints use landmarks and zones inferred from those images alone.');
    add(details,'p','The exercise covers five target objects. Other furniture, physical properties, routes and live room permissions remain unverified.');
    if (array(grade?.extras).length) add(details,'p','Other fits · '+list(grade.extras));
    const reasons = [...new Set(array(trial?.reasons).map(item => {
      if (typeof item !== 'string') return 'Unspecified check';
      const [layout,issue] = item.split('/');
      return issue && Object.hasOwn(scenes,layout) ? scenes[layout]+' · '+explain(issue) : explain(item);
    }))];
    if (reasons.length) {
      const failures = add(details,'ul');
      for (const item of reasons) add(failures,'li',item);
    }
    inspect.onclick = () => {
      details.hidden = !details.hidden;
      inspect.setAttribute('aria-expanded',String(!details.hidden));
      inspect.lastChild.textContent = details.hidden ? 'Inspect results' : 'Hide results';
      if (!details.hidden) title.focus();
    };
    inspect.lastChild.textContent = 'Inspect results';
  }
  draw();
})();
