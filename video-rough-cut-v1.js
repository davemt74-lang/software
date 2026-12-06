(() => {
  'use strict';
  if (window.VP3VideoRoughCutV1) return;
  const endpoint = document.currentScript?.dataset.roughCutEndpoint;

  const element = (tag, text = '') => {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
  };
  function button(label, action) {
    const node = element('button', label);
    node.type = 'button';
    node.addEventListener('click', action);
    return node;
  }
  function localUrl(value, path) {
    try {
      const url = new URL(value, location.href);
      return url.origin === location.origin && url.pathname.endsWith(path) ? url.href : '';
    } catch { return ''; }
  }
  const seconds = ms => (ms / 1000).toFixed(3).replace(/\.?0+$/, '');
  const validRange = take => Number.isSafeInteger(take.in_ms) && Number.isSafeInteger(take.out_ms)
    && take.in_ms >= 0 && take.out_ms - take.in_ms >= 100 && take.out_ms <= take.duration_ms;

  function mount({host, scope, current, csrf, story=null}) {
    const api = localUrl(endpoint, '/api/video-rough-cut-v1.php');
    if (!api) return null;
    const root = element('section');
    root.className = 'vp3-video-rough-cut';
    const label = element('label', 'Source project');
    const projects = element('select');
    label.append(projects);
    const list = element('ol');
    list.setAttribute('aria-label', 'Draft take order');
    const summary = element('p');
    summary.className = 'vp3-video-rough-cut-summary';
    const status = element('p');
    status.setAttribute('role', 'status');
    const draft = element('a', 'Open draft in Video Editor');
    draft.hidden = true;
    const previewSlot = element('div');
    let project = null, takes = [], nextBefore = 0, request = null, projectsFailed = false;
    let closed = false, activePlayer = null, pendingSave = null;

    const active = () => !closed && root.isConnected && current();
    const more = button('More projects', () => void loadProjects(nextBefore));
    const refresh = button('Reload takes', () => void loadProject());
    const save = button('Save rough cut', event => { if (event.isTrusted) void saveDraft(); });
    const picker = element('div');
    picker.className = 'vp3-video-rough-cut-picker';
    if(story)picker.append(element('strong',story.title),refresh);
    else picker.append(label, more, refresh);
    root.append(picker, status, list, previewSlot, summary, save, draft);
    host.replaceChildren(root);
    projects.append(new Option('Choose a saved project', ''));
    projects.addEventListener('change', () => void loadProject());

    function closePreview() {
      if (!activePlayer) return;
      activePlayer.pause();
      activePlayer.removeAttribute('src');
      activePlayer.load();
      activePlayer = null;
      previewSlot.replaceChildren();
    }
    function pausePreview() {
      if (document.hidden) activePlayer?.pause();
    }
    document.addEventListener('visibilitychange', pausePreview);

    function sync() {
      const saving = request !== null || pendingSave !== null;
      const included = takes.filter(take => take.included);
      const valid = included.length > 0 && included.every(validRange);
      const total = valid ? included.reduce((sum, take) => sum + take.out_ms - take.in_ms, 0) : 0;
      projects.disabled = saving || projects.options.length < 2;
      more.hidden = !nextBefore && !projectsFailed;
      more.disabled = saving;
      more.textContent = projectsFailed ? 'Retry projects' : 'More projects';
      refresh.hidden = !story && !projects.value;
      refresh.disabled = request !== null;
      save.hidden = !takes.length || !draft.hidden;
      save.disabled = request !== null || !pendingSave && (!valid || total > 86400000);
      save.textContent = pendingSave ? 'Retry save' : 'Save rough cut';
      summary.textContent = !takes.length || !draft.hidden ? '' : !included.length ? 'Select the takes to include.'
        : !valid ? 'Set an in and out point within each selected take.'
          : total > 86400000 ? 'Shorten the draft to 24 hours or less.'
            : `${included.length} selected · ${seconds(total)} seconds`;
      takes.forEach((take, index) => {
        take.checkbox.checked = take.included;
        take.checkbox.disabled = saving || take.duration_ms < 100;
        take.inField.disabled = take.outField.disabled = saving || !take.included;
        take.inField.max = take.outField.max = seconds(take.duration_ms);
        take.up.disabled = saving || index === 0;
        take.down.disabled = saving || index === takes.length - 1;
        take.preview.disabled = saving;
        take.note.textContent = take.duration_ms < 100 ? 'Preview to check the take length.' : '';
      });
    }

    async function call(action, payload, apply) {
      if (!active() || request) return;
      const controller = new AbortController();
      request = controller;
      const timeout = setTimeout(() => controller.abort(),20000);
      sync();
      try {
        const response = await fetch(api, {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
          headers: {'Content-Type':'application/json','X-VP3-Working-Attention':scope.binding},
          body: JSON.stringify({action, csrf_token:csrf, ...payload}),
        });
        const data = await response.json();
        if (!active() || controller.signal.aborted) return;
        if (!response.ok || data.ok !== true) {
          if (action === 'projects') projectsFailed = true;
          // A server or transport error can arrive after a commit. Reuse its operation ID.
          if (response.status < 500) pendingSave = null;
          if ([401,403,419].includes(response.status)) {
            closePreview();
            project = null;
            takes = [];
            list.replaceChildren();
            projects.replaceChildren(new Option('Choose a saved project',''));
            nextBefore = 0;
            draft.hidden = true;
          }
          status.textContent = data.error || 'The rough cut could not be verified.';
          return;
        }
        apply(data);
      } catch {
        if (active()) {
          if (action === 'projects') projectsFailed = true;
          status.textContent = pendingSave ? 'Save could not be confirmed. Retry the same draft.'
            : 'Could not load video projects or takes. Try again.';
        }
      } finally {
        clearTimeout(timeout);
        if (request === controller) request = null;
        if (active()) sync();
      }
    }

    async function loadProjects(before = 0) {
      status.textContent = 'Loading video projects…';
      await call('projects', {before}, data => {
        projectsFailed = false;
        const known = new Set(Array.from(projects.options, option => option.value));
        for (const row of data.projects) {
          if (!known.has(String(row.id))) projects.append(new Option(row.title, String(row.id)));
        }
        nextBefore = data.next_before;
        status.textContent = projects.options.length > 1 ? '' : 'Save a video project before creating a rough cut.';
      });
    }
    function arrange(take, offset) {
      const index = takes.indexOf(take);
      const destination = index + offset;
      if (request || pendingSave || destination < 0 || destination >= takes.length) return;
      [takes[index], takes[destination]] = [takes[destination], takes[index]];
      list.replaceChildren(...takes.map(item => item.row));
      sync();
      take.checkbox.focus({preventScroll:true});
    }
    function preview(take) {
      closePreview();
      const source = localUrl(take.media_url, '/media-library-file-v86.php');
      if (!source) return;
      const video = element('video');
      video.controls = true;
      video.playsInline = true;
      video.preload = 'metadata';
      video.setAttribute('aria-label', take.title);
      activePlayer = video;
      video.addEventListener('loadedmetadata', () => {
        if (!active() || activePlayer !== video || !Number.isFinite(video.duration)) return;
        const length = Math.min(86400000, Math.round(video.duration * 1000));
        if (length < 100) {
          take.included = false;
          take.duration_ms = 0;
          status.textContent = 'This take is shorter than the editor’s minimum clip length.';
        } else {
          const suggested = !take.edited && take.in_ms === 0 && take.out_ms === take.duration_ms;
          take.duration_ms = take.duration_ms > 0 ? Math.min(take.duration_ms, length) : length;
          if (suggested) {
            take.out_ms = take.duration_ms;
            take.outField.value = seconds(take.out_ms);
          }
          status.textContent = '';
        }
        sync();
      }, {once:true});
      video.addEventListener('error', () => {
        if (active() && activePlayer === video) status.textContent = 'This browser could not preview the take.';
      }, {once:true});
      previewSlot.replaceChildren(video, button('Close preview', closePreview));
      video.src = source;
      video.focus({preventScroll:true});
    }

    function takeRow(value) {
      const take = {...value, included:value.duration_ms >= 100, edited:false};
      const row = take.row = element('li');
      const choice = element('label');
      take.checkbox = element('input');
      take.checkbox.type = 'checkbox';
      take.checkbox.addEventListener('change', () => { take.included = take.checkbox.checked; sync(); });
      choice.append(take.checkbox, element('span', take.shot_title ? take.shot_title+' · '+take.title : take.title));
      const controls = element('div');
      controls.className = 'vp3-video-rough-cut-controls';
      for (const [key, text, field] of [['in_ms','In (s)','inField'],['out_ms','Out (s)','outField']]) {
        const time = take[field] = element('input');
        time.type = 'number';
        time.min = '0';
        time.step = '0.001';
        time.value = seconds(take[key]);
        time.setAttribute('aria-label', text + ' for ' + take.title);
        time.addEventListener('input', () => {
          take.edited = true;
          take[key] = Math.round(time.valueAsNumber * 1000);
          sync();
        });
        const label = element('label', text);
        label.append(time);
        controls.append(label);
      }
      take.up = button('Up', () => arrange(take, -1));
      take.down = button('Down', () => arrange(take, 1));
      take.up.setAttribute('aria-label', 'Move ' + take.title + ' up');
      take.down.setAttribute('aria-label', 'Move ' + take.title + ' down');
      take.preview = button('Preview take', () => preview(take));
      take.preview.setAttribute('aria-label', 'Preview ' + take.title);
      take.note = element('small');
      const actions = element('div');
      actions.className = 'vp3-video-rough-cut-actions';
      actions.append(take.up, take.down, take.preview);
      row.append(choice, controls, actions, take.note);
      return take;
    }

    async function loadProject() {
      closePreview();
      takes = [];
      project = null;
      pendingSave = null;
      draft.hidden = true;
      draft.removeAttribute('href');
      list.replaceChildren();
      if (!story && !projects.value) { status.textContent = ''; sync(); return; }
      status.textContent = 'Loading approved takes…';
      const source=story?{production_id:story.production_id,story_id:story.story_id}:{project_id:Number(projects.value)};
      await call(story?'story_preview':'preview', source, data => {
        project = data.project;
        takes = data.takes.map(takeRow);
        list.replaceChildren(...takes.map(take => take.row));
        status.textContent = takes.length ? '' : story?'No approved video takes for this story yet. Review submitted takes in Chat.':'Approve videos routed to this project in Chat to start a rough cut.';
      });
    }
    async function saveDraft() {
      if (!project || save.disabled || !active()) return;
      closePreview();
      pendingSave ??= {
        ...(story?{production_id:story.production_id,story_id:story.story_id}:{project_id:project.id}), project_revision:project.revision,
        operation_id:Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2,'0')).join(''),
        takes:takes.filter(take => take.included).map(({asset_id,review_revision,duration_ms,in_ms,out_ms}) =>
          ({asset_id,review_revision,duration_ms,in_ms,out_ms})),
      };
      status.textContent = 'Saving rough cut…';
      await call(story?'story_save':'save', pendingSave, data => {
        const url = localUrl(data.draft?.editor_url, '/video-editor.php');
        if (!url) throw new Error('Invalid editor link');
        const editor = new URL(url);
        if (scope.cid>0) {
          editor.searchParams.set('agent',String(scope.agent||'system'));
          editor.searchParams.set('conversation_id',String(scope.cid));
        }
        pendingSave = null;
        draft.href = editor.href;
        draft.hidden = false;
        status.textContent = 'Rough cut saved.';
        draft.focus({preventScroll:true});
      });
    }
    if(story)void loadProject();else void loadProjects();
    return {dispose() {
      closed = true;
      request?.abort();
      closePreview();
      document.removeEventListener('visibilitychange', pausePreview);
      root.remove();
    }};
  }

  window.VP3VideoRoughCutV1 = Object.freeze({mount});
})();
