(() => {
  'use strict';
  const script = document.currentScript;
  if (!script?.dataset.vp3Visit || window.vp3ConfirmProfileVisit) return;
  const ticket = script.dataset.vp3Visit;
  const url = new URL(script.dataset.endpoint, location.href);
  if (url.origin !== location.origin) return;
  let timer, pending;
  const visible = () => document.visibilityState === 'visible' && !document.prerendering && window.top === window;
  function confirmVisit() {
    if (pending) return pending;
    if (!visible()) return Promise.resolve(false);
    clearTimeout(timer);
    pending = fetch(url, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
      body: new URLSearchParams({vp3_visit: ticket})
    }).then(response => response.status === 204).catch(() => false);
    return pending;
  }
  function onVisibility() {
    clearTimeout(timer);
    if (!pending && visible()) timer = setTimeout(confirmVisit, 2500);
  }
  function onInteraction(event) {
    if (event.isTrusted && visible()) void confirmVisit();
  }
  window.vp3ConfirmProfileVisit = confirmVisit;
  document.addEventListener('visibilitychange', onVisibility);
  document.addEventListener('prerenderingchange', onVisibility);
  window.addEventListener('pageshow', onVisibility);
  window.addEventListener('pagehide', () => clearTimeout(timer));
  for (const event of ['pointerdown', 'keydown', 'wheel']) {
    document.addEventListener(event, onInteraction, {capture:true, passive:true});
  }
  onVisibility();
})();
