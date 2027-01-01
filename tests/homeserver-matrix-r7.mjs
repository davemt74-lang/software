// One matrix row. Execute the two selected snapshots with synthetic browser
// events and in-memory transport. No push provider, user session, or camera.
import assert from 'node:assert/strict';
import {existsSync, readFileSync} from 'node:fs';
import {join} from 'node:path';
import vm from 'node:vm';

const [cloud, phone] = process.argv.slice(2);
const {ids, caption, cloud: c, phone: p} = JSON.parse(readFileSync(0, 'utf8'));
const read = (dir, path) => readFileSync(join(dir, path), 'utf8');
assert.ok([0,1].includes(c) && [0,1].includes(p));
assert.deepEqual(caption, {title:'Test', body:'Ready'});
assert.ok(ids.length && new Set(ids).size === ids.length);
const base = 'https://fixture.invalid/vp3/';
const ref = ids[0].replaceAll('-', '');
const packet = {v:1, event_ref:ref, receipt_token:'A'.repeat(43), display:caption};
const callbacks = {}, shown = [], requests = [], cached = [], opened = [];
const self = {
  location:new URL('phone-service-worker-v1.js', base),
  addEventListener:(name, fn) => { callbacks[name] = fn; },
  registration:{scope:base+'phone-location.php',
    showNotification:async (title, opts) => shown.push({title, ...structuredClone(opts)})},
  clients:{claim:async()=>{}, matchAll:async()=>[], openWindow:async url=>opened.push(url)},
  skipWaiting:async()=>{}
};
const caches = {has:async()=>false, delete:async()=>true,
  open:async()=>({addAll:async entries=>cached.push(...entries)})};
let preview = {ok:true, preview_result:'unavailable'};
const fetch = async (url, opts) => {
  requests.push({url, method:opts.method, cache:opts.cache, credentials:opts.credentials, body:JSON.parse(opts.body)});
  const data = url === base+'api/phone-location-v1.php' ? preview : {ok:true};
  return {ok:true, status:200, json:async()=>data};
};
vm.runInNewContext(read(phone, 'phone-service-worker-v1.js'),
  {self, caches, fetch, URL, TextEncoder, btoa, AbortController, setTimeout, clearTimeout});
const fire = (name, data={}) => {
  const pending = [];
  callbacks[name]({...data, waitUntil:task=>pending.push(task)});
  return Promise.all(pending);
};
await fire('install');
await fire('activate');
assert.deepEqual(cached.sort(), ['css','html','js'].map(ext=>base+'phone-offline-shopping.'+ext));
for (const path of ['api/phone-location-v1.php', 'api/homeserver-connection-v1200.php',
    'chat.php', 'phone-location.php?private=1']) {
  await fire('fetch', {request:{method:'GET', url:base+path, mode:'navigate'},
    respondWith:()=>assert.fail('private response intercepted')});
}
const push = item => fire('push', {data:{text:()=>JSON.stringify(item)}});
await push({...packet, reaction_cue:'private'});
assert.deepEqual([shown, requests], [[], []]);
// Revocation overrides a previously authorized dispatch caption on either phone.
const check = {url:base+'api/phone-location-v1.php', method:'POST', cache:'no-store',
  credentials:'same-origin', body:{action:'push_preview', event_ref:ref}};
await push(packet);
assert.deepEqual(requests, [check]);
assert.equal(shown.length, 0);
if (p) {
  // A stale mixed preview must be refused by R7 even after a Cloud rollback.
  preview = {ok:true, preview_result:'unavailable', activity_preview:caption};
  await push(packet);
  assert.equal(shown.length, 0);
  assert.deepEqual(requests, [check, check]);
}
requests.length = 0;
preview = {ok:true, activity_preview:caption, already_seen:false};
await Promise.all([push(packet), push(packet)]);
await push(packet);
assert.deepEqual(requests, [check, {url:base+'api/phone-push-receipt-v1.php', method:'POST',
  cache:'no-store', credentials:'omit', body:{event_ref:ref, receipt_token:packet.receipt_token,
    kind:'displayed', preview_result:'activity'}}]);
assert.equal(shown.length, 1);
assert.deepEqual([shown[0].title, shown[0].body, shown[0].data], ['Test', 'Ready', {v:1, event_ref:ref}]);
await fire('notificationclick', {notification:{...shown[0], close(){}}});
assert.deepEqual(opened, [base+'phone-location.php?push_event='+ref]);

// The released Cloud has no isolated draft editor. Never load the other
// checkout's editor to make the released side look like it supports one.
const client = {window:{}, setTimeout:fn=>queueMicrotask(fn), DOMException};
vm.runInNewContext(read(phone, 'phone-connection-health-v1.js'), client);
const {read:retry} = client.window.VP3PhoneReadsV1;
let reads = 0, sends = 0;
const timeout = () => { throw Object.assign(Error('timeout'), {code:'network'}); };
const turns = await retry('chat_status', ()=>++reads === 1 ? timeout() : ids, ()=>true);
await assert.rejects(retry('chat_send', ()=>{ sends++; timeout(); }, ()=>true), {code:'network'});
assert.deepEqual([reads, sends], [2, 1]);
assert.equal(existsSync(join(cloud, 'chat-home-r7.js')), Boolean(c));
let projected = null, after = null;
if (c) {
  const Feed = vm.runInNewContext(read(cloud,'chat-home-r7.js')+'\nPrivateMainFeed');
  const feed = new Feed({owner:'1', agent:'0', thread:'7'});
  const grant = {source:'phone', actor:'limited', origin:'phone-thread', revision:1,
    enabled:true, authors:['phone','agent']};
  assert.ok(feed.channel(grant));
  const rows = turns.map(id=>({...grant, owner:'1', agent:'0', destination:'7',
    author:'agent', version:1, id, text:caption.body}));
  for (const row of rows) {
    assert.equal(feed.project({...row, owner:'2'}), false);
    assert.ok(feed.project(row));
    assert.equal(feed.project(row), false);
  }
  projected = feed.visible().length;
  assert.equal(projected, ids.length);
  assert.ok(feed.channel({...grant, revision:2, enabled:false}));
  assert.equal(feed.project(rows[0]), false);
  after = feed.visible().length;
  assert.equal(after, 0);
}

// Simulate the selected Cloud's response at the phone UI boundary. The separate
// HTTP suite checks authorization with synthetic inputs. No hardware is tested.
async function diagnostics() {
  const route = read(cloud, 'api/phone-location-v1.php');
  const supported = route.includes("require __DIR__.'/phone-diagnostics-r7.php'");
  assert.equal(supported, Boolean(c));
  if (!supported) {
    assert.doesNotMatch(route, /['"]check['"]/);
    assert.match(route, /'Unknown action\.', 422/);
  }
  assert.equal(existsSync(join(phone, 'phone-diagnostics-r7.js')), Boolean(p));
  if (!p) return 'unavailable';
  const nodes = new Map();
  function get(id) {
    if (!nodes.has(id)) nodes.set(id, {
      addEventListener(name,fn){ this[name] = fn; }, toggleAttribute(){},
      showModal(){ this.open = true; }
    });
    return nodes.get(id);
  }
  const window = {isSecureContext:true, addEventListener(){}};
  const document = {getElementById:get, querySelector:()=>null, addEventListener(){}};
  let captures = 0;
  const navigator = {onLine:true, mediaDevices:{getUserMedia(){ captures++; }}};
  const calls = [];
  const device = {id:'1'.repeat(32), generation:2, status:'approved', role:'owner'};
  const fetch = async (url, opts) => {
    calls.push([url, opts.method, opts.cache, JSON.parse(opts.body)]);
    return {ok:supported, status:supported?200:422, json:async()=>supported ?
      {ok:true, revision:'b'.repeat(64), busy:false, device_id:device.id,
        generation:device.generation, expires_at:Math.floor(Date.now()/1000)+60} : {ok:false}};
  };
  vm.runInNewContext(read(phone,'phone-diagnostics-r7.js'), {window, document, navigator, fetch,
    AbortController, performance, setTimeout, clearTimeout, setInterval, clearInterval});
  const app = window.VP3PhoneDiagnosticsR7({busy:()=>false});
  const button = name=>get('phone-diagnostics-'+name);
  app.bind(device, true);
  assert.equal(button('open').hidden, false);
  button('open').click({isTrusted:true});
  try {
    await new Promise(resolve=>setImmediate(resolve));
    assert.deepEqual(calls, [['api/phone-location-v1.php?diagnostics_r7=1','POST','no-store',
      {action:'check', device_id:device.id, generation:device.generation}]]);
    for (const key of ['audio','video']) assert.equal(button(key).disabled, !supported);
    assert.equal(button('share').disabled, true);
    assert.equal(captures, 0);
  } finally {
    button('stop').click();
  }
  return supported ? 'available' : 'refused';
}
console.log(JSON.stringify({cache_entries:cached.length, private_cached:0,
  synthetic_notifications:shown.length, preview_receipts:requests.length-1,
  private_projection:c?'scoped':'unavailable', projected_once:projected, after_revocation:after,
  read_attempts:reads, send_attempts:sends, diagnostics:await diagnostics()}));
