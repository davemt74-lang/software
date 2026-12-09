(() => {
  'use strict';
  window.VP3DraftPhoneReview = (host, draft, context, isCurrent) => {
    if (!host || !['prepared','write_failed'].includes(draft?.status) || draft.connection_changed
        || !/^[a-f0-9]{64}$/.test(draft.edit_revision || '')) return;
    const endpoint = new URL(context.endpoint, location.href);
    if (endpoint.origin !== location.origin) return;
    const details = document.createElement('details');
    const title = document.createElement('summary');
    title.textContent = 'Notification details';
    const status = document.createElement('p');
    const list = document.createElement('ul');
    const retry = document.createElement('button');
    retry.type = 'button'; retry.textContent = 'Refresh notification details';
    details.append(title, status, list, retry);
    host.replaceChildren(details);
    const current = () => details.isConnected && isCurrent();
    async function refresh() {
      if (!current() || document.hidden || retry.disabled) return;
      retry.disabled = true;
      try {
        const {endpoint:unused, ...scope} = context;
        const response = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store',
          headers:{'Content-Type':'application/json'},body:JSON.stringify({...scope, action:'draft_phone_review',
            draft_id:draft.id, edit_revision:draft.edit_revision})});
        const data = await response.json();
        if (!response.ok || !data.ok || !Array.isArray(data.notification?.phones)) throw Error();
        if (!current()) return;
        status.textContent = data.notification.summary;
        list.replaceChildren(...data.notification.phones.map(phone => {
          const line = document.createElement('li');
          line.textContent = phone.name + ' · ' + phone.reason;
          return line;
        }));
      } catch {
        if (current()) status.textContent = 'Phone reminder status could not be confirmed. Refresh to retry.';
      } finally { retry.disabled = false; }
    }
    retry.addEventListener('click', refresh);
    if (document.hidden) document.addEventListener('visibilitychange', refresh, {once:true});
    else void refresh();
  };
})();
