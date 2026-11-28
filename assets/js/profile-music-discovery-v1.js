(() => {
  'use strict';
  const panel = document.querySelector('[data-profile-music]');
  if (!panel) return;
  const musicTab = document.querySelector('[data-profile-tab="music"]');
  const allowed = /^(?:profileMusic(?:Title|Notice|Albums|Recordings)|music-(?:album|track)-[1-9][0-9]{0,15})$/;
  let interrupted = false, arrived = false;
  const stop = () => { interrupted = true; };
  for (const event of ['pointerdown', 'keydown', 'wheel', 'touchstart']) document.addEventListener(event, stop, {capture:true, passive:true});
  const showMusic = () => { musicTab?.click(); };
  const focus = () => {
    if (interrupted || arrived || !panel.isConnected) return;
    const id = panel.dataset.musicArrival;
    if (!allowed.test(id || '')) return;
    const target = document.getElementById(id);
    if (!target || !panel.contains(target)) return;
    showMusic(); target.tabIndex = -1; target.focus({preventScroll:true}); target.scrollIntoView({block:'center', behavior:'auto'});
    arrived = document.activeElement === target;
    // The validated query retains the exact destination on reload. Consume
    // only its own native fragment, which WebKit can reapply on later styles.
    const ownHash = location.hash === '#' + id || location.hash === '#music'
      || id === 'profileMusicAlbums' && location.hash === '#music-albums'
      || id === 'profileMusicRecordings' && location.hash === '#music-recordings';
    if (arrived && ownHash && typeof history.replaceState === 'function') {
      history.replaceState(history.state, '', location.pathname + location.search);
    }
  };
  const ready = async () => {
    try { await document.fonts?.ready; } catch (_) {}
    requestAnimationFrame(() => requestAnimationFrame(focus));
  };
  if (document.readyState === 'complete') void ready();
  else window.addEventListener('load', ready, {once:true});
  const hashTab = () => {
    if (location.hash === '#music' || /^#music-(?:album|track)-[1-9][0-9]{0,15}$/.test(location.hash)
        || ['#music-albums', '#music-recordings'].includes(location.hash)) showMusic();
  };
  if (!panel.dataset.musicArrival) hashTab();
  window.addEventListener('hashchange', hashTab);
  const audio = [...panel.querySelectorAll('audio')];
  for (const player of audio) player.addEventListener('play', () => {
    for (const other of audio) if (other !== player && !other.paused) other.pause();
  });
  for (const image of panel.querySelectorAll('.profile-music-cover')) {
    const remove = () => image.remove(); image.addEventListener('error', remove, {once:true});
    if (image.complete && !image.naturalWidth) remove();
  }
})();
