'use strict';

// Fitness owns photo selection, capture and review. The phone only requests a
// short-lived handoff after the holder chooses Meal Photo or Upload Meal.
window.VP3PhoneMealV1 = function (request, pairedPhone) {
  const get = id => document.getElementById('phone-' + id);
  const launcher = get('apps'), shortcut = get('app-meal'), feedback = get('app-meal-status');
  const camera = get('camera'), toggle = get('camera-apps-toggle'), menu = get('camera-apps');
  const upload = get('camera-meal'), notice = get('camera-meal-status');
  let expanded = false, idle = false, checked = false, scope = null, opening = null;
  const home = get('home'), help = get('meal-help'), message = get('meal-message');
  const sites = {fitness:'https://fitness.vp3.me/',fourbag:'https://fourbag.com/'};
  let apps = null, updateIcons = null, homeAttempt = null, away = false;
  get('meal-close')?.addEventListener('click',()=>help.close());

  // Only request app availability on a visible, approved Owner Home screen. The
  // server decides which services are linked and checks personal use separately.
  function ownerHome() {
    if (!home || home.hidden || away || document.hidden || expanded || navigator.onLine === false || window.VP3PageLeavingV1?.()) return null;
    const phone = pairedPhone();
    return phone?.status === 'approved' && phone.role === 'owner' && phone.connected !== false &&
      phone.expires_at * 1000 > Date.now() ? phone : null;
  }
  function sameHome(item) {
    const phone = ownerHome();
    return item && apps === item && phone?.id === item.id && phone.generation === item.generation &&
      phone.local_media_scope === item.credential;
  }
  function setAttempt(attempt) {
    homeAttempt?.resume?.();
    homeAttempt = attempt;
    if (home) home.toggleAttribute('data-opening-meal',!!attempt);
  }
  function clearApps() {
    apps = null;
    setAttempt(null);
    if (help?.open) help.close();
    updateIcons?.();
  }
  function visible(key) {
    return Object.hasOwn(sites,key) && sameHome(apps) && apps[key] === true;
  }
  function launch(key) {
    if (visible(key) && !homeAttempt) location.assign(sites[key]);
  }
  async function syncApps() {
    const phone = ownerHome();
    if (!phone) { if (apps) clearApps(); return; }
    if (!sameHome(apps)) {
      clearApps();
      apps = {id:phone.id,generation:phone.generation,credential:phone.local_media_scope,refresh:0};
    }
    const item = apps;
    if (item.pending || Date.now() < item.refresh || homeAttempt) return item.pending;
    item.pending = request('connected_apps',{device_id:item.id}).catch(()=>null);
    const result = await item.pending;
    if (!sameHome(item)) return;
    item.pending = null;
    item.refresh = Date.now() + (result ? 30000 : 10000);
    item.known = typeof result?.fitness === 'boolean';
    item.fitness = result?.fitness === true;
    item.fourbag = result?.fourbag === true;
    item.eligible = item.fitness && result?.eligible === true;
    updateIcons?.();
    return item;
  }
  function explain(text) {
    if (!ownerHome() || !help) return;
    message.textContent = text;
    if (!help.open) help.showModal();
  }
  function handoff(result,direct) {
    if (result.eligible !== true || typeof result.proof !== 'string' ||
        !/^[0-9]{10}\.[a-f0-9]{32}\.[a-f0-9]{64}$/.test(result.proof)) throw Error();
    // Release any R7 local lens only after approval. No image is sent here.
    window.dispatchEvent(new Event('vp3:camera-stop-all'));
    location.assign((direct ? 'https://fitness.vp3.me/?camera=meal#upload-meal/' : 'https://fitness.vp3.me/#upload-meal/') + result.proof);
  }
  async function openHome() {
    if (!ownerHome() || homeAttempt) return;
    // Retry a negative check immediately if the owner just linked Fitness.
    if (apps && !apps.eligible) apps.refresh = 0;
    const check = syncApps();
    const item = apps;
    const attempt = {};
    setAttempt(attempt);
    const valid = () => sameHome(item) && homeAttempt === attempt;
    try {
      await check;
      if (!valid()) return;
      if (!item.eligible) {
        if (!item.known) explain('Couldn’t check your VP3 Fitness connection. Please try again.');
        else if (item.fitness) explain('VP3 Fitness is linked, but Meal Photo is unavailable. Check your connection and try again.');
        else explain('Link VP3 Fitness to this VP3 account and use a personal, unassigned Owner phone. Then try Meal Photo again.');
        return;
      }
      // On a cold start Home can paint before the first camera status arrives.
      // Wait only for that check, never for a live camera session to finish.
      if (!checked) {
        await new Promise(resolve=>{
          const timer = setTimeout(resolve,3000);
          attempt.resume = () => { clearTimeout(timer); resolve(); };
        });
        if (!valid()) return;
      }
      if (!idle) {
        explain('Wait for the camera check to finish or close any active camera request or recording. Then try again.');
        return;
      }
      const result = await request('meal_open',{device_id:item.id});
      if (!valid() || !idle) return;
      handoff(result,true);
    } catch {
      if (valid()) {
        item.refresh = 0;
        explain('Couldn’t open Meal Photo. Check your VP3 Fitness connection and try again.');
      }
    } finally {
      if (homeAttempt === attempt) setAttempt(null);
    }
  }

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
    if (!phone?.id || (phone.role && phone.role !== 'owner') || phone.connected === false || phone.expires_at * 1000 <= Date.now()) return null;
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
    void syncApps();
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
      handoff(result,false);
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
  const hide = () => { clearApps(); reset(); };
  const resume = () => { away = false; void sync(); };
  document.addEventListener('visibilitychange',() => document.hidden ? hide() : resume());
  window.addEventListener('blur',() => { away = true; clearApps(); });
  window.addEventListener('focus',resume);
  window.addEventListener('pageshow',resume);
  window.addEventListener('pagehide',hide);
  window.addEventListener('offline',hide);
  return {sync,dismiss,openHome,visible,launch,onApps(listener){updateIcons=listener;},camera(isExpanded,isIdle,isChecked=true) {
    if (!isIdle && idle) setAttempt(null);
    expanded = isExpanded;
    idle = isIdle;
    checked = isChecked;
    if (checked) homeAttempt?.resume?.();
    void sync();
  }};
};
