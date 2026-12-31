(() => {
  'use strict';
  const script = document.currentScript;
  if (!script || window.top !== window.self || window.__vp3UsageV1) return;
  const {usageApi: api, usageScope: scope, usageIssued, usageCsrf: csrf} = script.dataset;
  if (!api || !scope || !csrf || new URL(api, location.href).origin !== location.origin) return;
  window.__vp3UsageV1 = true;
  const request = {cache: 'no-store', credentials: 'same-origin', redirect: 'error', headers: {'X-VP3-Usage': scope}};
  const panel = document.querySelector('#devices-usage');
  const refresh = panel?.querySelector('[data-usage-refresh]');
  const report = panel?.querySelector('[data-usage-report]');
  const status = panel?.querySelector('[data-usage-status]');
  const foreground = () => !document.hidden && document.hasFocus();
  let disabled = false, generation = 0;
  function forget() {
    generation++;
    if (report) report.replaceChildren();
    if (status) status.textContent = 'Reload the page to verify this sign-in.';
  }

  // No page names, input values, client clock timestamps or persistent tab IDs.
  // Do not infer use from page load, focus, playback, polling or agent events.
  function observe() {
    const tab = Array.from(crypto.getRandomValues(new Uint8Array(12)), b => b.toString(16).padStart(2,'0')).join('');
    const base = Date.now();
    let start = null, last = 0, wall = base, timer, sequence = 0, gap = false, wasActive = false;
    function flush(stop) {
      clearTimeout(timer);
      if (start === null || disabled) return;
      const tick = performance.now(), elapsed = tick - start, now = Date.now();
      const suspended = elapsed > 35000 || Math.abs(now - wall - elapsed) > 5000;
      if (suspended || !navigator.onLine) {
        gap = true;
        start = null;
        wasActive = false;
        return;
      }
      const idle = tick - last >= 120000;
      const seconds = Math.min(30, Math.max(0, Math.floor((Math.min(tick, last + 120000) - start) / 1000)));
      const active = !stop && !idle && foreground();
      if (seconds || (!active && wasActive)) {
        const body = new URLSearchParams({csrf_token:csrf, tab, seq:String(++sequence), seconds:String(seconds),
          at:String(Number(usageIssued) + Math.floor((now - base) / 1000)), gap:gap?'1':'0', active:active?'1':'0'});
        gap = false;
        wasActive = active;
        fetch(api, {...request, method:'POST', body, keepalive:true}).then(response => {
          if (response.status === 403 || response.status === 401) { disabled = true; forget(); }
          if (!response.ok) gap = true;
        }).catch(() => { gap = true; });
      }
      start = active ? tick : null;
      wall = now;
      if (active) schedule();
    }
    function schedule() {
      timer = setTimeout(() => flush(false), Math.min(30000, Math.max(1, last + 120000 - performance.now())));
    }
    function use(event) {
      if (!event.isTrusted || disabled || !foreground()) return;
      if (!navigator.onLine) { gap = true; return; }
      const tick = performance.now();
      if (start !== null && (tick - last > 120000 || tick - start > 35000)) flush(true);
      last = tick;
      if (start === null) { start = tick; wall = Date.now(); schedule(); }
    }
    for (const name of ['pointerdown','keydown','wheel','touchstart','touchmove']) {
      addEventListener(name, use, {passive:true, capture:true});
    }
    addEventListener('blur', () => flush(true));
    document.addEventListener('visibilitychange', () => { if (document.hidden) flush(true); });
    addEventListener('pagehide', () => { flush(true); forget(); });
    addEventListener('offline', () => flush(true));
  }
  observe();
  if (!report || !refresh || !status) return;

  function node(tag, text, cls) {
    const item = document.createElement(tag);
    if (text != null) item.textContent = text;
    if (cls) item.className = cls;
    return item;
  }
  const duration = value => {
    if (value == null) return '—';
    const minutes = Math.floor(value / 60);
    const hours = Math.floor(minutes / 60);
    if (hours >= 24) return Math.floor(hours/24)+'d '+(hours%24)+'h '+(minutes%60)+'m';
    if (hours) return hours+'h '+(minutes%60)+'m';
    if (minutes) return minutes+'m '+(value%60)+'s';
    return value+'s';
  };
  function render(data) {
    const date = new Intl.DateTimeFormat(undefined,{timeZone:data.timezone,month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});
    const stamp = value => value ? date.format(value*1000) : '—';
    const field = (title, value) => {
      const row = node('div');
      row.append(node('dt',title),node('dd',value));
      return row;
    };
    const card = p => {
      const el = node('article', null, 'usage-device');
      const top = node('div',null,'usage-heading');
      const label = node('h4',p.label);
      const state = p.reason || (p.active ? 'Active now' : p.state==='unconfirmed'
        ? 'Unconfirmed' : p.current ? 'Current' : 'Seen in the past day');
      top.append(label,node('span',state,p.active?'usage-live':'usage-state'));
      el.append(top);
      if (p.current) el.append(node('strong','This browser','usage-current'));
      const fields = node('dl');
      fields.append(field('Signed in', stamp(p.signed)),field('Signed-in time',duration(p.duration)),
        field('Last restored',stamp(p.restored)), field('Last contact', stamp(p.last)),
        field('Last active',stamp(p.lastActive)),field('Active today',duration(p.usage.today)),
        field('This week',duration(p.usage.week)),field('This month',duration(p.usage.month)));
      if (p.reason) fields.append(field('Access ended',stamp(p.ended)));
      el.append(fields);
      return el;
    };
    const totals = node('dl',null,'usage-summary');
    totals.append(field('Confirmed profiles',data.confirmed),field('Unconfirmed',data.unconfirmed),
      field('Active now',data.active),
      field('Today',duration(data.usage.today)),field('This week',duration(data.usage.week)),
      field('This month',duration(data.usage.month)));
    const fragment = document.createDocumentFragment();
    fragment.append(totals);
    if (data.partial) fragment.append(node('p','Some activity was unconfirmed. These totals cover confirmed intervals only.','usage-warning'));
    const devices = node('div',null,'usage-devices');
    for (const p of data.profiles) devices.append(card(p));
    fragment.append(devices);
    if (data.history.length) {
      const history = node('details');
      history.append(node('summary','Sign-in history · '+data.history.length+' ended'));
      const list = node('div',null,'usage-devices');
      for (const p of data.history) list.append(card(p));
      history.append(list);
      fragment.append(history);
    }
    report.replaceChildren(fragment);
    status.textContent = 'As of '+stamp(data.asOf)+' · '+data.timezone+' · Week starts Monday';
  }
  async function load() {
    if (disabled) return;
    const check = ++generation;
    refresh.disabled = true;
    status.textContent = 'Checking your devices…';
    try {
      const response = await fetch(api, request);
      if (check !== generation) return;
      if ([401,403].includes(response.status)) { forget(); return; }
      if (!response.ok) throw new Error();
      const data = await response.json();
      if (check === generation) render(data);
    } catch (_) {
      if (check !== generation) return;
      report.replaceChildren();
      status.textContent = 'Device information is temporarily unavailable. Try Refresh.';
    } finally { refresh.disabled = false; }
  }
  refresh.addEventListener('click',load);
  addEventListener('pageshow', event => { if (event.persisted) load(); });
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
      if (entries.some(entry => entry.isIntersecting)) { observer.disconnect(); load(); }
    });
    observer.observe(panel);
  } else load();
})();
