// The web page and Browser Companion share a renderer, never credentials or cached state.
(() => {
  const panel = document.getElementById('annotation-progress');
  const endpoint = panel.dataset.endpoint;
  const review = panel.querySelector('[data-review]');
  const dismiss = panel.querySelector('[data-dismiss]');
  const summary = panel.querySelector('[data-summary]');
  const steps = panel.querySelector('[data-steps]');
  let revision = 0;

  if (!endpoint) chrome.storage.onChanged.addListener((changes, area) => {
    if (area !== 'local' || (!changes.device_token && !changes.base_url)) return;
    ++revision;
    steps.replaceChildren();
    summary.textContent = '';
    review.disabled = false;
    panel.hidden = true;
  });

  async function load(action) {
    if (!endpoint) return message('annotation_progress');
    const body = new URLSearchParams({action, csrf_token: panel.querySelector('[name=csrf_token]').value});
    const response = await fetch(endpoint, {method:'POST', body, credentials:'same-origin', mode:'same-origin', redirect:'error'});
    const data = await response.json();
    if (!response.ok || !data.ok) throw new Error(data.error?.message || 'Try again later.');
    return data;
  }

  async function refresh(action) {
    const current = ++revision;
    review.disabled = true;
    if (dismiss) dismiss.hidden = true;
    summary.textContent = 'Checking progress…';
    steps.replaceChildren();
    try {
      const {state} = await load(action);
      if (current !== revision) return;
      summary.textContent = state.completion_percent === null
        ? 'Some setup records are unavailable.'
        : 'Annotation setup ' + state.completion_percent + '% complete. Optional steps do not affect progress.';
      for (const step of Object.values(state.milestones)) {
        const item = document.createElement('li');
        const status = step.complete === null ? 'unavailable' : step.complete ? 'done' : step.optional ? 'optional' : 'to do';
        item.textContent = step.label + ' · ' + status;
        steps.append(item);
      }
      if (dismiss) dismiss.hidden = state.milestones.extension_connected.complete !== false
        || state.milestones.extension_offer_dismissed.complete;
    } catch (error) {
      if (current === revision) summary.textContent = error.message || 'Annotation progress is unavailable.';
    } finally {
      if (current === revision) review.disabled = false;
    }
  }
  review.addEventListener('click', () => refresh('review'));
  dismiss?.addEventListener('click', () => refresh('dismiss'));
})();
