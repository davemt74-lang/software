(() => {
  'use strict';
  const byId = id => document.getElementById(id);
  const form = byId('qr-editor');
  const card = byId('qr-card');
  const canvas = byId('contact-code');
  const status = byId('qr-status');
  const labels = {name:'Name', company:'Company', phone:'Phone', email:'Email'};
  let key;
  const encoder = new TextEncoder();
  const boxes = Array.from(form.querySelectorAll('[data-share]'));
  function restore(values) {
    for (const box of boxes) {
      const field = box.dataset.share;
      const input = form.elements[field];
      const value = typeof values?.[field] === 'string' ? values[field] : '';
      box.checked = Boolean(value);
      input.disabled = !box.checked;
      input.value = value;
    }
  }
  function selected() {
    const values = {};
    for (const box of boxes) {
      if (!box.checked) continue;
      const input = form.elements[box.dataset.share];
      const value = input.value.trim();
      if (!value || value.length > input.maxLength || /[\u0000-\u001f\u007f]/.test(value) || !input.validity.valid) {
        throw Error('Enter a valid ' + labels[box.dataset.share].toLowerCase() + '.');
      }
      values[box.dataset.share] = value;
    }
    if (!Object.keys(values).length) throw Error('Choose at least one detail to share.');
    return values;
  }
  function escapeText(text) {
    return text.replace(/[\\;,]/g, ch => '\\' + ch);
  }
  function fold(line) {
    let bytes = 0, folded = '';
    for (const ch of line) {
      const size = encoder.encode(ch).length;
      if (bytes + size > 75) { folded += '\r\n '; bytes = 1; }
      folded += ch;
      bytes += size;
    }
    return folded;
  }
  function draw(values) {
    const displayName = values.name || values.company || values.phone || values.email;
    const lines = ['BEGIN:VCARD','VERSION:3.0','FN:' + escapeText(displayName),
      'N:' + escapeText(values.name || '') + ';;;;'];
    for (const [field,property] of [['company','ORG'],['phone','TEL'],['email','EMAIL']]) {
      if (values[field]) lines.push(property + ':' + escapeText(values[field]));
    }
    lines.push('END:VCARD');
    qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];
    const qr = qrcode(0,'M');
    qr.addData(lines.map(fold).join('\r\n') + '\r\n','Byte');
    qr.make();
    const modules = qr.getModuleCount(), scale = 8, quiet = 4;
    canvas.width = canvas.height = (modules + 2 * quiet) * scale;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = '#000';
    for (let y = 0; y < modules; y++) {
      for (let x = 0; x < modules; x++) {
        if (qr.isDark(y,x)) ctx.fillRect((x + quiet)*scale, (y + quiet)*scale, scale, scale);
      }
    }
    const list = byId('shared-details');
    list.replaceChildren();
    for (const [field,value] of Object.entries(values)) {
      const dt = document.createElement('dt'), dd = document.createElement('dd');
      dt.textContent = labels[field];
      dd.textContent = value;
      list.append(dt, dd);
    }
    form.hidden = true;
    card.hidden = false;
  }
  for (const box of boxes) {
    box.onchange = () => {
      const input = form.elements[box.dataset.share];
      input.disabled = !box.checked;
      if (box.checked) input.focus();
    };
  }
  form.onsubmit = event => {
    event.preventDefault();
    status.textContent = '';
    let values;
    try { values = selected(); } catch (err) { status.textContent = err.message; return; }
    try { draw(values); } catch {
      status.textContent = 'Could not create the QR code. Try shorter contact details or reload the page.';
      return;
    }
    try { localStorage.setItem(key, JSON.stringify(values)); }
    catch { status.textContent = 'Your code is ready. This browser could not remember your choices.'; }
    byId('edit-qr').focus({preventScroll:true});
  };
  function edit() {
    card.hidden = true;
    form.hidden = false;
    status.textContent = '';
    boxes[0].focus();
  }
  byId('edit-qr').onclick = edit;
  byId('forget-qr').onclick = () => {
    try { localStorage.removeItem(key); }
    catch { status.textContent = 'Could not forget this card. Check browser storage permissions.'; return; }
    canvas.width = canvas.height = 0;
    byId('shared-details').replaceChildren();
    restore({});
    edit();
    status.textContent = 'Saved contact card removed from this browser.';
  };
  async function openCard() {
    let scope = byId('my-contact-qr').dataset.scope;
    if (!scope) {
      status.textContent = 'Checking your phone connection…';
      try {
        const response = await fetch('api/phone-location-v1.php', {
          method:'POST', credentials:'same-origin', cache:'no-store',
          headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
          body:JSON.stringify({action:'status'})
        });
        const result = await response.json();
        if (!response.ok || !result.ok || result.device?.status !== 'approved' ||
            !/^[a-f0-9]{32}$/.test(result.device.id)) throw Error();
        scope = 'phone-' + result.device.id;
      } catch {
        status.textContent = 'Open your contact QR from an approved phone.';
        return;
      }
    }
    key = 'vp3.contact-qr.v1.' + scope;
    status.textContent = '';
    form.hidden = false;
    try {
      const saved = localStorage.getItem(key);
      if (saved) { restore(JSON.parse(saved)); draw(selected()); }
    } catch { restore({}); }
  }
  openCard();
  window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
})();
