(() => {
  const report = document.querySelector('main[data-visit]');
  if (!report) return;
  const locate = () => {
    const missing = location.hash.startsWith('#finding-') && !document.getElementById(location.hash.slice(1));
    report.querySelector('[data-missing-finding]').hidden = !missing;
  };
  locate();
  window.addEventListener('hashchange', locate);
  try {
    const key = 'vp3.findings.v1.' + report.dataset.visit;
    const previous = JSON.parse(localStorage.getItem(key));
    const snapshot = {};
    for (const row of report.querySelectorAll('section[data-result]')) {
      snapshot[row.id] = row.dataset.result;
      if (previous && previous[row.id] !== row.dataset.result) row.querySelector('[data-changed]').hidden = false;
    }
    if (['ready', 'limited'].includes(report.dataset.coverage)) localStorage.setItem(key, JSON.stringify(snapshot));
  } catch { /* Viewing a report also works with browser storage disabled. */ }
})();
