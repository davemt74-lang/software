import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { test } from 'node:test';

const worker = vm.createContext({ self: {}, importScripts() {}, TextEncoder, TextDecoder });
vm.runInContext(readFileSync(new URL('../companion-card-qr-worker.js', import.meta.url), 'utf8'), worker);
const parse = value => JSON.parse(JSON.stringify(worker.parseContact(value)));
const vcard = (...lines) => ['BEGIN:VCARD', ...lines, 'END:VCARD'].join('\r\n');

test('vCard chooses formatted name and preferred contact methods and retains alternatives', () => {
  const card = parse(vcard('VERSION:4.0', 'N:Ng;Ava;;;', 'FN:Ava Ng',
    'EMAIL:info@example.org', 'item1.EMAIL;PREF=1:mailto:ava@example.org',
    'EMAIL:AVA@example.org', 'TEL;TYPE=work:555-0200', 'TEL;TYPE=PREF:tel:555-0100;ext=9'));
  assert.deepEqual(card, {kind:'contact', fields:{
    name:['Ava Ng'], company:[], email:['ava@example.org','info@example.org'],
    phone:['555-0100 ext. 9','555-0200']
  }});
});

test('vCard supports quoted-printable soft breaks, folded fields, and escaped separators', () => {
  const card = parse(vcard('VERSION:2.1', 'FN;CHARSET=UTF-8;ENCODING=QUOTED-PRINTABLE:Jos=C3=',
    '=A9 Lopez', 'ORG:Design\\;West;Ser', ' vices').replaceAll('\r\n', '\r'));
  assert.deepEqual(card.fields.name, ['José Lopez']);
  assert.deepEqual(card.fields.company, ['Design;West · Services']);
});

test('structured names preserve prefix, given names, family name and suffix', () => {
  assert.deepEqual(parse(vcard('N:Lee;Alex;Sam;Dr.;Jr.')).fields.name, ['Dr. Alex Sam Lee Jr.']);
});

test('MECARD supports Unicode names, escaped delimiters, and multiple phones', () => {
  const card = parse('MECARD:N:Muñoz,Ana;ORG:North\\;West;TEL:555-0101;TEL:555-0102;EMAIL:ana@example.org;;');
  assert.deepEqual(card.fields, { name:['Ana Muñoz'], company:['North;West'], email:['ana@example.org'], phone:['555-0101','555-0102'] });
});

test('unrelated, incomplete, and multiple contact records do not populate the form', () => {
  for (const payload of ['', 'https://example.org/', 'WIFI:S:Example;;',
    'BEGIN:VCARD\nFN:Incomplete', vcard('URL:https://example.org/'),
    vcard('FN:A')+'\n'+vcard('FN:B'), 'MECARD:URL:https://example.org/;;']) {
    assert.deepEqual(parse(payload), {kind:'other'});
  }
});

test('ignores oversized, binary, and unusable fields and keeps valid siblings', () => {
  const card = parse(vcard('FN:'+'a'.repeat(121), 'FN;ENCODING=BASE64:UUE=',
    'ORG:Field Services', 'TEL:unknown', 'EMAIL:invalid address'));
  assert.deepEqual(card.fields, {name:[], company:['Field Services'], email:[], phone:[]});
});
