(() => {
  'use strict';
  const dialog = document.getElementById('musicFolder');
  if (!dialog) return;
  const find = selector => dialog.querySelector(selector);
  const notice = find('[role=status]');
  const code = find('input');
  const pair = find('[data-pair]');
  const disconnect = find('[data-action=disconnect]');
  const pause = find('[data-action=pause]');
  const {owner, workspace, csrf, api} = dialog.dataset;
  let timer, expiry, busy = false;
  function clearCode() {
    clearInterval(timer);
    clearTimeout(expiry);
    pair.hidden = true;
    code.value = '';
    find('[data-copy]').textContent = 'Copy code';
  }
  async function manage(action) {
    if (busy) return;
    if (action === 'disconnect' && !confirm('Stop folder uploads and revoke this connection? Songs already uploaded will stay in your library.')) return;
    busy = true;
    dialog.querySelectorAll('[data-action]').forEach(button => button.disabled = true);
    notice.removeAttribute('data-error');
    try {
      const res = await fetch(api, {method:'POST',credentials:'same-origin',redirect:'error',
        body:new URLSearchParams({action, owner, workspace, csrf_token:csrf})});
      const data = await res.json();
      if (!dialog.open) return;
      if (!res.ok || !data.ok) throw new Error(data.error || 'Could not check this connection.');
      if (data.code) {
        clearCode();
        code.value = data.code + ' ' + new URL(api,location.href).href;
        pair.hidden = disconnect.hidden = false;
        code.select();
        notice.textContent = 'Waiting for Windows setup. Keep the code private.';
        timer = setInterval(() => manage('status'), 7000);
        expiry = setTimeout(() => { clearCode(); manage('status'); }, 600000);
        return;
      }
      if (data.connected || !data.pending) clearCode();
      find('[data-setup]').hidden = data.connected;
      find('[data-active]').hidden = !data.connected;
      disconnect.hidden = !data.connected && !data.pending;
      disconnect.textContent = data.connected ? 'Disconnect' : 'Cancel connection';
      if (data.connected) {
        pause.dataset.action = data.paused ? 'resume' : 'pause';
        pause.textContent = data.paused ? 'Resume uploads' : 'Pause uploads';
        const states = {ok:'Connected · Scan complete',scanning:'Connected · Scanning',retry:'Some files need another attempt. Check the local scan log.',
          missing:'Folder unavailable. Check the drive on your computer.'};
        notice.textContent = data.paused ? 'Uploads paused' : (states[data.state] || 'Connected · Waiting for the first scan');
        const last = data.last_scan ? new Date(data.last_scan*1000).toLocaleString() : 'Waiting for Windows';
        find('[data-summary]').textContent = 'Last check · ' + last + '\nSongs added · ' + data.uploads;
      } else notice.textContent = data.pending ? 'Waiting for Windows setup. A new code replaces the previous one.' :
        action === 'disconnect' ? 'Disconnected. Your songs are unchanged. The Windows task will remove itself on its next check.' : 'No folder connected';
    } catch (error) {
      notice.dataset.error = '';
      notice.textContent = error.message || 'Connection unavailable. Refresh to retry.';
    } finally {
      busy = false;
      dialog.querySelectorAll('[data-action]').forEach(button => button.disabled = false);
    }
  }
  document.getElementById('musicFolderOpen').addEventListener('click', () => {
    dialog.showModal();
    manage('status');
  });
  dialog.addEventListener('cancel', clearCode);
  dialog.querySelector('form').addEventListener('submit', clearCode);
  dialog.addEventListener('close', clearCode);
  dialog.addEventListener('click', async event => {
    const action = event.target.dataset.action;
    if (action) manage(action);
    if (event.target.hasAttribute('data-copy')) {
      code.select();
      try { await navigator.clipboard.writeText(code.value); event.target.textContent = 'Copied'; }
      catch { notice.textContent = 'Select the code and press Ctrl+C to copy.'; }
    }
  });
})();
