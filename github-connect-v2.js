(() => {
  'use strict';
  const create = (tag, text, className) => {
    const element = document.createElement(tag);
    if (text) element.textContent = text;
    if (className) element.className = className;
    return element;
  };
  const local = value => {
    try {
      const address = new URL(value, location.href);
      return address.origin === location.origin && !address.username && !address.password ? address : null;
    } catch { return null; }
  };
  async function readState(config, signal) {
    const endpoint = local(config.stateEndpoint);
    if (!endpoint || !/^[1-9]\d*$/.test(config.ownerKey || '')) throw Error('Reload GitHub settings to continue.');
    const response = await fetch(endpoint, {
      method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error', signal,
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action:'state',owner_key:config.ownerKey,csrf_token:config.csrf})
    });
    const data = await response.json();
    if (!response.ok || data.ok !== true || data.owner_key !== config.ownerKey ||
        typeof data.state?.connected !== 'boolean' || !Array.isArray(data.state.repositories)) {
      const error = Error([401,403,419].includes(response.status)
        ? 'Your VP3 account or session changed. Reload this page before connecting GitHub.'
        : 'GitHub status could not be confirmed. Reopen settings to try again.');
      error.contextChanged = [401,403,419].includes(response.status) || response.ok && data.owner_key !== config.ownerKey;
      throw error;
    }
    return data.state;
  }

  // The callback sends no token or provider code. The opener verifies the saved state itself.
  if (document.body.dataset.githubPopupResult) {
    const data = document.body.dataset;
    if (data.githubOrigin !== location.origin || !/^[a-f0-9]{32}$/.test(data.popupAttempt || '') || !/^[1-9]\d*$/.test(data.ownerKey || '')) return;
    const message = {channel:'vp3-github-auth-v2',owner:data.ownerKey,attempt:data.popupAttempt,result:data.githubPopupResult};
    try { window.opener?.postMessage(message, location.origin); } catch {}
    if (typeof BroadcastChannel === 'function') {
      const channel = new BroadcastChannel(`vp3-github-auth:${data.ownerKey}:${data.popupAttempt}`);
      channel.postMessage(message);
      channel.close();
    }
    if (data.githubPopupResult === 'connected') window.close();
    return;
  }

  const connection = document.querySelector('[data-github-connection]');
  if (connection) {
    const config = connection.dataset;
    const form = connection.querySelector('[data-github-auth]');
    const button = form?.querySelector('button[type="submit"]');
    const status = connection.querySelector('[data-github-auth-status]');
    let popup = null, attempt = '', pending = false, finishing = false, disposed = false;
    let timer = 0, closeTimer = 0, channel = null, request = null;
    const notify = kind => {
      if (window.parent !== window) window.parent.postMessage({channel:'vp3-github-settings-v2',owner:config.ownerKey,kind}, location.origin);
    };
    const stop = () => { clearInterval(timer); clearTimeout(closeTimer); channel?.close(); channel = null; };
    const retry = message => {
      stop(); pending = finishing = false;
      if (button) button.disabled = false;
      if (status) status.textContent = message;
    };
    async function completed(message, source) {
      if (disposed || !pending || finishing || message?.channel !== 'vp3-github-auth-v2' ||
          message.owner !== config.ownerKey || message.attempt !== attempt || source && source !== popup) return;
      finishing = true; stop();
      status.textContent = 'Confirming your GitHub connection…';
      try {
        request = new AbortController();
        const state = await readState(config, request.signal);
        if (disposed) return;
        if (message.result !== 'connected') {
          try { popup?.close(); } catch {}
          retry('GitHub did not finish authorization. You can try again.');
          return;
        }
        if (!state.connected) throw Error('GitHub did not save a current connection. Start authorization again.');
        notify('changed');
        location.reload();
      } catch (error) {
        if (disposed) return;
        if (error.contextChanged) {
          connection.querySelector('.github-settings')?.replaceChildren(create('p', error.message));
          notify('context-changed');
        } else retry(error.message);
      }
    }
    window.addEventListener('message', event => {
      if (event.origin === location.origin) void completed(event.data, event.source);
    });
    form?.addEventListener('submit', event => {
      if (pending || finishing) { event.preventDefault(); return; }
      if (config.githubOrigin !== location.origin) {
        event.preventDefault();
        status.textContent = 'Open VP3 at the public HTTPS address configured in GitHub App setup, then connect again.';
        return;
      }
      attempt = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
      const name = `vp3-github-${attempt}`;
      try { popup = window.open('about:blank', name, 'popup,width=620,height=760,resizable=yes,scrollbars=yes'); } catch { popup = null; }
      if (!popup) {
        event.preventDefault();
        retry('The GitHub window could not open. Allow popups for VP3 and try again.');
        return;
      }
      form.target = name;
      form.elements.popup_attempt.value = attempt;
      pending = true; button.disabled = true;
      status.textContent = 'Continue in the GitHub window. Your VP3 page will stay here.';
      if (typeof BroadcastChannel === 'function') {
        channel = new BroadcastChannel(`vp3-github-auth:${config.ownerKey}:${attempt}`);
        channel.addEventListener('message', event => void completed(event.data, null));
      }
      const deadline = Date.now() + 600000;
      timer = setInterval(() => {
        if (popup.closed) {
          clearInterval(timer);
          closeTimer = setTimeout(() => { if (pending && !finishing) retry('The GitHub window closed. You can try again.'); }, 400);
        } else if (Date.now() > deadline) {
          try { popup.close(); } catch {}
          retry('GitHub authorization expired. Start again.');
        }
      }, 500);
    });
    if (config.githubSettingsChanged === '1') notify('changed');
    window.addEventListener('pagehide', () => {
      disposed = true; stop(); request?.abort();
      try { if (pending) popup?.close(); } catch {}
    }, {once:true});
  }

  const admin = document.querySelector('[data-github-admin]');
  if (!admin) return;
  admin.querySelector('[data-github-copy-cron]')?.addEventListener('click', async event => {
    const command = admin.querySelector('[data-github-cron-command]');
    const status = admin.querySelector('[data-github-cron-copy-status]');
    if (!command || !status) return;
    const button = event.currentTarget, text = command.textContent.trim();
    button.disabled = true;
    let copied = false;
    try { await navigator.clipboard.writeText(text); copied = true; } catch {}
    if (!copied) {
      command.focus();
      const selection = window.getSelection(), range = document.createRange();
      range.selectNodeContents(command); selection?.removeAllRanges(); selection?.addRange(range);
      try { copied = document.execCommand('copy'); } catch {}
      if (copied) selection?.removeAllRanges();
    }
    status.textContent = copied ? 'Cron command copied.' : 'Command selected. Press Ctrl+C or ⌘C to copy.';
    button.disabled = false;
  });
  let dialog = null, frame = null, trigger = null, feedback = null, fallback = null;
  let timeout = 0, generation = 0, request = null, frameDocument = null, contentObserver = null, disposed = false;
  const status = admin.querySelector('[data-github-admin-status]');
  const leaveFrame = () => {
    contentObserver?.disconnect(); contentObserver = null;
    frameDocument?.removeEventListener('keydown', frameEscape);
    frameDocument = null;
  };
  const frameEscape = event => {
    if (event.key === 'Escape' && !event.defaultPrevented) { event.preventDefault(); dialog?.close(); }
  };
  function resizeModal() {
    if (!dialog?.open || !frameDocument) return;
    const content = frameDocument.querySelector('.github-settings');
    if (!content) return;
    const height = Math.ceil(content.getBoundingClientRect().height + dialog.querySelector('header').getBoundingClientRect().height + 2);
    dialog.style.height = Math.min(Math.max(360, height), innerHeight - (innerWidth <= 600 ? 24 : 40)) + 'px';
  }
  async function refresh() {
    request?.abort(); request = new AbortController();
    const current = ++generation;
    try {
      const state = await readState(admin.dataset, request.signal);
      if (disposed || current !== generation) return;
      admin.querySelector('[data-github-account]').textContent = state.connected ? '@' + state.login : 'Not connected';
      admin.querySelector('[data-github-repo-count]').textContent = String(state.repositories.length);
      trigger.textContent = state.connected ? 'Manage GitHub' : 'Connect GitHub';
      status.textContent = state.connected ? 'Your GitHub connection is up to date.' : 'Connect your GitHub account to choose repositories.';
    } catch (error) {
      if (disposed || current !== generation || error.name === 'AbortError') return;
      admin.querySelector('[data-github-account]').textContent = 'Status unavailable';
      admin.querySelector('[data-github-repo-count]').textContent = '—';
      status.textContent = error.message;
      if (error.contextChanged) { trigger.disabled = true; dialog?.close(); }
    }
  }
  function mount(button) {
    const address = local(button.dataset.githubConnectUrl);
    const endpoint = local(admin.dataset.stateEndpoint);
    if (!address || !endpoint || address.pathname !== new URL('../connection-github.php', endpoint).pathname ||
        button.dataset.ownerKey !== admin.dataset.ownerKey || !/^[1-9]\d*$/.test(admin.dataset.ownerKey || '')) return;
    trigger = button;
    dialog = create('dialog', '', 'github-connect-dialog');
    dialog.setAttribute('aria-labelledby', 'github-connect-title');
    const header = create('header'), title = create('h2', 'Connect GitHub'); title.id = 'github-connect-title';
    const close = create('button', '×', 'github-connect-close'); close.type = 'button'; close.setAttribute('aria-label', 'Close GitHub connection');
    close.addEventListener('click', () => dialog.close()); header.append(title, close);
    feedback = create('p', 'Opening your GitHub settings…', 'github-connect-feedback'); feedback.setAttribute('role', 'status');
    frame = create('iframe'); frame.title = 'GitHub account and repository settings'; frame.hidden = true;
    const link = create('a', 'Open GitHub settings in a new tab'); link.href = address.href; link.target = '_blank'; link.rel = 'noopener noreferrer';
    fallback = create('p', '', 'github-connect-fallback'); fallback.append(link); fallback.hidden = true;
    dialog.append(header, feedback, fallback, frame); document.body.append(dialog);
    const unavailable = () => {
      leaveFrame(); frame.hidden = true;
      feedback.textContent = 'GitHub settings could not open here. Try again, or use the link below.';
      fallback.hidden = false;
    };
    frame.addEventListener('load', () => {
      leaveFrame(); clearTimeout(timeout);
      if (!dialog?.open) return;
      try {
        const identity = frame.contentDocument?.body?.dataset;
        if (identity?.vp3SpecialistSettings !== 'github' || identity.ownerUserId !== admin.dataset.ownerKey) { unavailable(); return; }
        frameDocument = frame.contentDocument; frameDocument.addEventListener('keydown', frameEscape);
        frame.hidden = false; feedback.textContent = ''; fallback.hidden = true;
        contentObserver = new ResizeObserver(resizeModal);
        const content = frameDocument.querySelector('.github-settings');
        if (content) contentObserver.observe(content);
        resizeModal();
        void refresh();
      } catch { unavailable(); }
    });
    dialog.addEventListener('close', () => {
      clearTimeout(timeout); leaveFrame();
      const closed = dialog; dialog = null; frame = null;
      closed.remove(); trigger?.focus();
    });
    address.search = new URLSearchParams({view:'specialist-settings',owner_user_id:admin.dataset.ownerKey}).toString();
    frame.src = address.href;
    dialog.showModal(); close.focus(); timeout = setTimeout(unavailable, 12000);
  }
  admin.querySelectorAll('[data-github-connect]').forEach(button => button.addEventListener('click', () => {
    if (!dialog?.open) mount(button);
  }));
  window.addEventListener('message', event => {
    if (!dialog?.open || event.origin !== location.origin || event.source !== frame?.contentWindow ||
        event.data?.channel !== 'vp3-github-settings-v2' || event.data.owner !== admin.dataset.ownerKey) return;
    if (event.data.kind === 'changed' || event.data.kind === 'context-changed') void refresh();
  });
  window.addEventListener('pagehide', () => { disposed = true; clearTimeout(timeout); request?.abort(); leaveFrame(); }, {once:true});
  window.addEventListener('resize', resizeModal);
})();
