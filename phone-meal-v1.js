'use strict';

// Fitness owns photo selection, capture and review. The phone only requests a
// short-lived handoff after the holder chooses Upload Meal.
window.VP3PhoneMealV1 = function (request, pairedPhone) {
  const get = id => document.getElementById('phone-' + id);
  const launcher = get('apps'), shortcut = get('app-meal'), feedback = get('app-meal-status');
  const camera = get('camera'), toggle = get('camera-apps-toggle'), menu = get('camera-apps');
  const upload = get('camera-meal'), notice = get('camera-meal-status');
  let expanded = false, idle = false, scope = null, opening = null;

  function dismiss(focus = true) {
    if (menu.hidden) return false;
    menu.hidden = true;
    toggle.setAttribute('aria-expanded','false');
    opening = null;
    upload.disabled = false;
    if (focus && !toggle.hidden) toggle.focus();
    return true;
  }
  function show(eligible) {
    toggle.hidden = upload.hidden = !eligible || !expanded;
    shortcut.hidden = !eligible || expanded;
    if (toggle.hidden) dismiss(false);
  }
  function reset() {
    scope = opening = null;
    shortcut.disabled = upload.disabled = false;
    feedback.textContent = notice.textContent = '';
    show(false);
  }
  function activePhone() {
    if (!idle || document.hidden || navigator.onLine === false || window.VP3PageLeavingV1?.()) return null;
    if (expanded ? !camera.open : launcher.hidden) return null;
    const phone = pairedPhone();
    if (!phone?.id || phone.connected === false || phone.expires_at * 1000 <= Date.now()) return null;
    return phone;
  }
  function current(item) {
    const phone = activePhone();
    return scope === item && phone?.id === item.id && phone.generation === item.generation
      && phone.local_media_scope === item.credential && expanded === item.camera;
  }
  // Use the existing camera and pairing updates for refreshes while a launcher
  // is visible. Never store the result across menu, account or device changes.
  async function sync() {
    const phone = activePhone();
    if (!phone) { if (scope) reset(); return; }
    if (!scope || !current(scope)) {
      reset();
      scope = {id:phone.id, generation:phone.generation, credential:phone.local_media_scope, camera:expanded, refresh:0};
    }
    if (opening || Date.now() < scope.refresh) return;
    const item = scope;
    const refresh = item.refresh = Date.now() + 30000;
    let eligible = false;
    try {
      const result = await request('meal_status',{device_id:item.id});
      eligible = result.eligible === true;
    } catch { /* Leave the ordinary camera controls available. */ }
    if (current(item) && item.refresh === refresh && !opening) show(eligible);
  }
  async function open(button) {
    const item = scope;
    if (!item || !current(item) || opening || button.hidden || (item.camera && menu.hidden)) return;
    const attempt = opening = {};
    const message = item.camera ? notice : feedback;
    message.textContent = '';
    button.disabled = true;
    try {
      const result = await request('meal_open',{device_id:item.id});
      if (!current(item) || opening !== attempt) return;
      if (result.eligible !== true || typeof result.proof !== 'string' ||
          !/^[0-9]{10}\.[a-f0-9]{32}\.[a-f0-9]{64}$/.test(result.proof)) throw Error();
      // R7 can hold a local preview while the ordinary camera is idle.
      // Stop its tracks before the Fitness shutter opens. No scene is sent.
      window.dispatchEvent(new Event('vp3:camera-stop-all'));
      location.assign('https://fitness.vp3.me/#upload-meal/' + result.proof);
    } catch {
      if (!current(item) || opening !== attempt) return;
      opening = null;
      button.disabled = false;
      item.refresh = Date.now() + 10000;
      show(false);
      message.textContent = 'Couldn’t open Upload Meal. Check your VP3 Fitness connection and try again.';
    }
  }
  shortcut.addEventListener('click',() => void open(shortcut));
  upload.addEventListener('click',() => void open(upload));
  toggle.addEventListener('click',() => {
    if (dismiss() || toggle.hidden || !scope || !current(scope)) return;
    menu.hidden = false;
    toggle.setAttribute('aria-expanded','true');
    upload.focus();
  });
  const outside = event => {
    if (!menu.hidden && !menu.contains(event.target) && !toggle.contains(event.target)) dismiss(false);
  };
  camera.addEventListener('pointerdown',outside);
  camera.addEventListener('focusin',outside);
  document.addEventListener('visibilitychange',() => document.hidden ? reset() : void sync());
  window.addEventListener('pagehide',reset);
  window.addEventListener('offline',reset);
  return {sync,dismiss,camera(isExpanded,isIdle) {
    expanded = isExpanded;
    idle = isIdle;
    void sync();
  }};
};
