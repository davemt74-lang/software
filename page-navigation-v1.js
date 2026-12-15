// WebKit can reject new same-origin requests after beforeunload, before
// pagehide runs. Only background polls consult this flag. Submissions,
// consent changes and keepalive cleanup must still reach their own handlers.
(() => {
  'use strict';
  if (window.VP3PageLeavingV1) return;

  let leaving = false;
  let parked = false;
  let recovery;
  function resume() {
    if (parked || !leaving) return;
    leaving = false;
    clearTimeout(recovery);
  }
  function interaction(event) {
    if (event.isTrusted && !document.hidden) resume();
  }

  window.addEventListener('beforeunload', () => {
    leaving = true;
    clearTimeout(recovery);
    // A canceled prompt or stopped navigation may deliver no pageshow.
    // Recover even on older browsers with no Navigation API.
    recovery = setTimeout(resume, 15000);
  }, {capture:true});
  window.addEventListener('pagehide', () => {
    parked = leaving = true;
    clearTimeout(recovery);
  }, {capture:true});
  window.addEventListener('pageshow', () => {
    parked = false;
    resume();
  }, {capture:true});
  window.navigation?.addEventListener?.('navigateerror', resume);
  window.addEventListener('focus', interaction);
  window.addEventListener('pointerdown', interaction, {capture:true,passive:true});
  window.addEventListener('keydown', interaction, {capture:true});
  window.VP3PageLeavingV1 = () => leaving;
})();
