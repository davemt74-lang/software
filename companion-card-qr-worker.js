'use strict';

importScripts('assets/vendor/jsQR-1.4.0.js');

function splitEscaped(value, delimiter) {
  const parts = [''];
  for (let i = 0; i < value.length; i++) {
    if (value[i] === '\\' && i + 1 < value.length) parts[parts.length - 1] += value[i] + value[++i];
    else if (value[i] === delimiter) parts.push('');
    else parts[parts.length - 1] += value[i];
  }
  return parts;
}

function plain(value) {
  return value.replace(/\\([\\;,:nN])/g, (_, ch) => /[nN]/.test(ch) ? ' ' : ch)
    .replace(/[\u0000-\u001f\u007f]+/g, ' ').trim();
}

function quotedPrintable(value, params) {
  const bytes = [];
  for (let i = 0; i < value.length; i++) {
    if (value[i] === '=' && /^[\da-f]{2}$/i.test(value.slice(i + 1, i + 3))) {
      bytes.push(parseInt(value.slice(i + 1, i + 3), 16));
      i += 2;
    } else {
      const ch = String.fromCodePoint(value.codePointAt(i));
      bytes.push(...new TextEncoder().encode(ch));
      i += ch.length - 1;
    }
  }
  const charset = params.match(/(?:^|;)CHARSET="?([^";]+)/i)?.[1] || 'utf-8';
  try { return new TextDecoder(charset).decode(Uint8Array.from(bytes)); }
  catch { return ''; }
}

function parseContact(payload) {
  const text = payload.replace(/^\uFEFF/, '').trim();
  const mecard = /^MECARD:/i.test(text);
  const notContact = {kind:'other'};
  if (!mecard && !/^BEGIN:VCARD(?:\r\n?|\n)/i.test(text)) return notContact;
  let entries;
  if (mecard) entries = splitEscaped(text.slice(7), ';');
  else {
    const lines = text.replace(/\r\n?/g, '\n').split('\n');
    if (lines.pop()?.toUpperCase() !== 'END:VCARD' ||
        lines.slice(1).some(line => /^(BEGIN|END):VCARD$/i.test(line))) return notContact;
    entries = [];
    for (const line of lines.slice(1)) {
      const previous = entries[entries.length - 1] || '';
      if (/;ENCODING=QUOTED-PRINTABLE[;:]/i.test(previous) && previous.endsWith('=')) {
        entries[entries.length - 1] = previous.slice(0, -1) + line.replace(/^[ \t]/, '');
      } else if (/^[ \t]/.test(line) && entries.length) entries[entries.length - 1] += line.slice(1);
      else entries.push(line);
    }
  }

  const fields = {name:[], company:[], email:[], phone:[]};
  const limits = {name:120, company:190, email:190, phone:80};
  for (const entry of entries) {
    const colon = entry.indexOf(':');
    if (colon < 1) continue;
    const [property, ...parameters] = entry.slice(0, colon).split(';');
    const key = property.split('.').pop().toUpperCase();
    const field = {FN:'name', N:'name', ORG:'company', EMAIL:'email', TEL:'phone'}[key];
    if (!field) continue;
    const params = parameters.join(';');
    let raw = entry.slice(colon + 1);
    if (/ENCODING=(?:B|BASE64)(?:;|$)/i.test(params)) continue;
    if (/ENCODING=QUOTED-PRINTABLE/i.test(params)) raw = quotedPrintable(raw, params);
    let value = plain(raw);
    if (key === 'N') {
      const parts = splitEscaped(raw, mecard ? ',' : ';').map(plain);
      const [family, given, middle, prefix, suffix] = parts;
      value = [prefix, given, middle, family, suffix].filter(Boolean).join(' ');
    } else if (key === 'ORG') {
      value = splitEscaped(raw, ';').map(plain).filter(Boolean).join(' · ');
    } else if (key === 'TEL') {
      value = value.replace(/^tel:/i, '').replace(/;ext=(\d+)$/i, ' ext. $1');
      if (!/\d/.test(value)) continue;
    } else if (key === 'EMAIL') {
      value = value.replace(/^mailto:/i, '');
      if (!/^[^\s@]+@[^\s@]+$/.test(value)) continue;
    }
    if (!value || value.length > limits[field]) continue;
    const pref = /(?:^|;)PREF=(\d+)(?:;|$)/i.exec(params);
    const rank = pref ? Math.max(1, Math.min(100, Number(pref[1]))) : /\bPREF\b/i.test(params) ? 1 : 101;
    fields[field].push({value, rank:key === 'N' ? 200 : rank});
  }

  let count = 0;
  for (const field of Object.keys(fields)) {
    const seen = new Set();
    fields[field] = fields[field].sort((a,b) => a.rank - b.rank).flatMap(({value}) => {
      const key = value.toLowerCase();
      if (seen.has(key)) return [];
      seen.add(key);
      return [value];
    });
    count += fields[field].length;
  }
  return count ? {kind:'contact', fields} : notContact;
}

self.onmessage = ({data}) => {
  const code = jsQR(data.data, data.width, data.height);
  self.postMessage(code ? parseContact(code.data) : {kind:'none'});
};
