(() => {
  'use strict';
  const formats = {mp3:'audio/mpeg', m4a:'audio/mp4', wav:'audio/wav', flac:'audio/flac', ogg:'audio/ogg', webm:'audio/webm'};
  const mime = name => formats[name.toLowerCase().split('.').pop()];

  // Store the read-only directory handle on this browser, separately for each VP3 account.
  async function preferences(owner, value) {
    const db = await new Promise((resolve, reject) => {
      const req = indexedDB.open('vp3-private-music-folders', 1);
      req.onupgradeneeded = () => req.result.createObjectStore('folders');
      req.onerror = () => reject(req.error);
      req.onsuccess = () => resolve(req.result);
    });
    return new Promise((resolve, reject) => {
      const tx = db.transaction('folders', value === undefined ? 'readonly' : 'readwrite');
      const store = tx.objectStore('folders');
      const req = value === undefined ? store.get(owner) : value === null ? store.delete(owner) : store.put(value, owner);
      tx.oncomplete = () => { db.close(); resolve(req.result); };
      tx.onabort = () => { db.close(); reject(tx.error); };
    });
  }

  async function* walk(directory) {
    for await (const entry of directory.values()) {
      if (entry.kind === 'directory') yield* walk(entry);
      else if (mime(entry.name)) yield entry;
    }
  }

  async function importFile(file, limit, post) {
    if (!file.size || file.size > limit) throw new Error('Empty file or recording exceeds the upload limit.');
    const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
    const hash = Array.from(new Uint8Array(digest), b => b.toString(16).padStart(2, '0')).join('');
    const begin = await post('begin', {media_type:'audio', mime_type:mime(file.name), title:file.name.replace(/\.[^.]+$/, ''),
      source:'watched_music', original_name:file.name, import_hash:hash});
    if (begin.existing_id) return false;
    const size = Math.min(begin.chunk_size || 1048576, 1048576);
    const total = Math.ceil(file.size / size);
    for (let i = 0; i < total; i++)
      await post('chunk', {token:begin.token, index:i, total_chunks:total, chunk:file.slice(i * size, (i + 1) * size)});
    const result = await post('finish', {token:begin.token});
    return !result.existing_id;
  }

  function mount(root, post, refresh) {
    const get = key => root.querySelector('[data-' + key + ']');
    const folder = get('music-folder');
    if (!folder) return;
    const owner = root.dataset.ownerKey;
    const pick = get('folder-pick'), scan = get('folder-scan'), forget = get('folder-forget'), auto = get('folder-auto');
    const fallback = get('folder-fallback'), files = get('music-files'), status = get('folder-status');
    const canMap = typeof window.showDirectoryPicker === 'function';
    pick.hidden = !canMap;
    fallback.hidden = canMap;
    let handle, busy = false;
    const imported = new Map();

    function controls() {
      pick.disabled = files.disabled = fallback.querySelector('input').disabled = busy;
      auto.disabled = scan.disabled = forget.disabled = !handle || busy;
    }
    async function persist() {
      try { await preferences(owner, handle ? {handle, auto:auto.checked} : null); return true; }
      catch { status.textContent = 'Folder settings could not be saved on this browser.'; return false; }
    }
    async function run(selection, automatic = false) {
      if (busy || (!selection && !handle)) return;
      busy = true;
      controls();
      let added = 0, skipped = 0, failed = 0, problem = '';
      try {
        if (!selection && await handle.queryPermission({mode:'read'}) !== 'granted') {
          if (automatic || await handle.requestPermission({mode:'read'}) !== 'granted') {
            status.textContent = 'Click Scan now to allow read access to ' + handle.name + '.';
            return;
          }
        }
        for await (const entry of selection || walk(handle)) {
          if (!mime(entry.name)) continue;
          try {
            const file = entry.kind === 'file' ? await entry.getFile() : entry;
            // resolve() distinguishes identical names in different subdirectories.
            const key = automatic || !selection ? JSON.stringify(await handle.resolve(entry)) : null;
            const stamp = file.size + '/' + file.lastModified;
            if (automatic && imported.get(key) === stamp) { skipped++; continue; }
            status.textContent = 'Checking ' + file.name + '…';
            if (await importFile(file, Number(folder.dataset.maxBytes), post)) added++;
            else skipped++;
            if (key) imported.set(key, stamp);
          } catch (error) { failed++; problem = entry.name + ' — ' + error.message; }
        }
        status.textContent = (selection ? 'Music import' : handle.name) + ' · ' + added + ' added, ' + skipped + ' already imported, ' + failed + ' failed.' + (problem ? ' ' + problem : '');
      } catch (error) { status.textContent = error.message; }
      finally { busy = false; controls(); if (added) await refresh(); }
    }

    pick.onclick = async () => {
      try {
        const choice = await window.showDirectoryPicker({mode:'read'});
        handle = choice; imported.clear(); auto.checked = false; controls(); await persist(); await run();
      } catch (error) { if (error.name !== 'AbortError') { status.textContent = error.message; fallback.hidden = false; } }
    };
    scan.onclick = () => run();
    forget.onclick = async () => {
      busy = true; handle = null; auto.checked = false; imported.clear(); controls();
      if (await persist()) status.textContent = 'Folder disconnected.';
      busy = false; controls();
    };
    auto.onchange = () => persist();
    for (const input of [files, fallback.querySelector('input')]) input.onchange = async () => {
      await run(Array.from(input.files)); input.value = '';
    };
    function check() { if (auto.checked) void run(null, true); }
    if (canMap) {
      busy = true; controls();
      preferences(owner).then(saved => {
        handle = saved?.handle; auto.checked = !!saved?.auto;
        if (handle) status.textContent = 'Connected folder: ' + handle.name;
      }).catch(() => { status.textContent = 'Folder settings are available for this session only.'; })
        .finally(() => { busy = false; controls(); check(); });
      setInterval(check, 60000);
      document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
    }
    const panel = get('music-lyrics'), title = get('lyrics-title'), text = get('lyrics-text'), enabled = get('lyrics-enabled');
    const player = get('lyrics-player');
    const save = get('lyrics-save'), transcribe = get('lyrics-transcribe'), close = get('lyrics-close'), info = get('lyrics-status');
    let id, revision, original, version = 0;
    function lock(value) { save.disabled = transcribe.disabled = text.disabled = enabled.disabled = value; }
    function display(track) {
      revision = track.revision; text.value = track.lyrics; enabled.checked = track.enabled;
      original = [text.value, enabled.checked];
      lock(false); transcribe.disabled = track.working;
      info.textContent = track.working ? 'Transcription in progress. Reopen to refresh.' : '';
    }
    function discard() { return !original || (text.value === original[0] && enabled.checked === original[1]) || confirm('Discard unsaved lyric changes?'); }
    async function open(assetId) {
      if (!discard()) return;
      const current = ++version;
      player.pause(); player.removeAttribute('src'); player.load(); player.hidden = true;
      id = assetId; original = null; panel.hidden = false; title.textContent = 'Lyrics'; text.value = ''; lock(true);
      info.textContent = 'Loading lyrics…'; panel.scrollIntoView({block:'start'});
      try {
        const result = await post('lyrics_read', {asset_id:id});
        if (current !== version) return;
        title.textContent = 'Lyrics · ' + result.title;
        if (result.playback) {
          const playback = new URL(result.playback,location.href);
          if (playback.origin === location.origin && playback.pathname.endsWith('/media-library-file-v86.php')) {
            player.src = playback.href; player.hidden = false;
          }
        }
        display(result.track);
      } catch (error) { if (current === version) info.textContent = error.message; }
    }
    async function change(action) {
      if (action === 'lyrics_transcribe' && ((text.value || original?.[0]) && !confirm('Replace these lyrics with a new transcription?'))) return;
      if (action === 'lyrics_transcribe' && original && enabled.checked !== original[1]) {
        info.textContent = 'Save your specialist setting before transcribing.'; return;
      }
      const current = version;
      lock(true); info.textContent = action === 'lyrics_save' ? 'Saving…' : 'Transcribing recording…';
      try {
        const result = await post(action, {asset_id:id, revision, lyrics:text.value, enabled:enabled.checked ? '1' : '0'});
        if (current !== version) return;
        display(result.track); info.textContent = action === 'lyrics_save' ? 'Saved.' : 'Transcribed. Review and edit the lyrics here.';
      } catch (error) { if (current === version) { lock(false); info.textContent = error.message; } }
    }
    save.onclick = () => change('lyrics_save');
    transcribe.onclick = () => change('lyrics_transcribe');
    close.onclick = () => { if (discard()) { version++; player.pause(); original = null; panel.hidden = true; } };
    const target = new URL(location.href).searchParams.get('lyrics');
    if (/^[1-9]\d*$/.test(target || '')) void open(target);
    return {open};
  }
  window.VP3MediaMusic = {mount};
})();
