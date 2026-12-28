import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const read = file => fs.readFileSync(new URL('../' + file, import.meta.url), 'utf8');
const endpoint = '/api/annotated-onboarding-v1.php';
const renderer = 'annotated-onboarding-v1.js';
for (const file of ['connected-browsers.php','browser-companion/options.html','chrome-extension-download.php']) {
  assert.ok(read(file).includes(renderer), file + ' missing shared progress UI');
}
const api = read('api/annotated-onboarding-v1.php');
for (const check of ['verify_csrf()', 'current_user()', 'vp3_extension_session_authenticate_v2001',
    'vp3_extension_session_has_capability_v2001', 'vp3_annotated_guard_v1', 'session_write_close()']) {
  assert.ok(api.includes(check), check);
}

// Exercise the real background handler with a paired installation in a subfolder.
const stored = {base_url:'https://example.test/app', device_token:'e'.repeat(64)};
const requests = [];
let handler, beforeReply = () => {};
const event = {addListener() {}};
const chrome = {
  runtime:{onMessage:{addListener(fn) { handler = fn; }}, onInstalled:event, onStartup:event},
  storage:{local:{get:async () => ({...stored})}},
  contextMenus:{onClicked:event}, alarms:{onAlarm:event, create() {}},
  notifications:{onClicked:event,onButtonClicked:event,onClosed:event},
  tabs:{onUpdated:event,onCreated:event,onRemoved:event}, permissions:{contains:async () => true}
};
const context = {
  chrome, URL, URLSearchParams, Headers, AbortController, setTimeout, clearTimeout, importScripts() {},
  vp3OrbInternalV1:sender => sender.internal,
  fetch:async (url,options) => {
    requests.push({url, options});
    beforeReply();
    return {ok:true, status:200, json:async () => ({ok:true,state:{completion_percent:100}})};
  }
};
vm.runInNewContext(read('browser-companion/background.js'), context);
const ask = internal => new Promise(resolve => handler({type:'annotation_progress', action:'dismiss'}, {internal}, resolve));
assert.equal((await ask(false)).ok, false);
assert.equal(requests.length, 0);
assert.equal((await ask(true)).value.state.completion_percent, 100);
assert.equal(requests[0].url, stored.base_url + endpoint);
assert.equal(requests[0].options.headers.get('Authorization'), 'Bearer ' + stored.device_token);
assert.equal(requests[0].options.body.toString(), 'action=review');
assert.equal(requests[0].options.credentials, 'omit');
beforeReply = () => { stored.device_token = 'f'.repeat(64); };
assert.equal((await ask(true)).ok, false, 'discard an in-flight response after an account switch');

// Neither surface should fetch or store onboarding details until the user asks.
for (const extension of [true, false]) {
  const calls = [];
  let invalidate;
  const review = {addEventListener:(_, fn) => {review.click = fn;}};
  const dismiss = {addEventListener:(_, fn) => {dismiss.click = fn;}};
  const summary = {};
  const steps = {items:[], replaceChildren() { this.items = []; }, append(item) { this.items.push(item); }};
  const panel = {dataset:extension ? {} : {endpoint}, querySelector:selector => ({
    '[data-review]':review, '[data-dismiss]':extension ? null : dismiss, '[data-summary]':summary,
    '[data-steps]':steps, '[name=csrf_token]':{value:'test-token'}
  })[selector]};
  const state = {completion_percent:null, milestones:{
    first_annotation_created:{label:'First', complete:null},
    extension_connected:{label:'Browser', optional:true, complete:false},
    extension_offer_dismissed:{label:'Skipped', optional:true, complete:false}
  }};
  vm.runInNewContext(read('browser-companion/' + renderer), {
    document:{getElementById:() => panel, createElement:() => ({})},
    chrome:{storage:{onChanged:{addListener(fn) { invalidate = fn; }}}},
    URLSearchParams,
    message:async type => { calls.push(type); return {state}; },
    fetch:async (url, options) => {
      assert.equal(url, endpoint);
      assert.equal(options.body.get('csrf_token'), 'test-token');
      calls.push(options.body.get('action'));
      return {ok:true,json:async () => ({ok:true,state})};
    }
  });
  assert.equal(calls.length, 0);
  await review.click();
  assert.match(summary.textContent, /unavailable/);
  assert.match(steps.items[0].textContent, /unavailable/);
  if (extension) {
    assert.deepEqual(calls, ['annotation_progress']);
    invalidate({device_token:{}}, 'local');
    assert.equal(steps.items.length, 0);
    assert.equal(panel.hidden, true);
  } else {
    assert.equal(dismiss.hidden, false);
    state.milestones.extension_offer_dismissed.complete = true;
    await dismiss.click();
    assert.deepEqual(calls, ['review','dismiss']);
    assert.equal(dismiss.hidden, true);
  }
}
console.log('ANNOTATED_ONBOARDING_UI_V1=PASS');
