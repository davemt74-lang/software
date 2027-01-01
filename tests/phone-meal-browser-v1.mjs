import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { localPort, preparePhoneSite } from './fixtures/phone-site-v1.mjs';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright');
const php = process.env.VP3_PHP_BINARY || 'php';
const repo = fileURLToPath(new URL('..', import.meta.url));
const root = mkdtempSync(tmpdir() + '/phone-meal-'), site = root + '/web', sessions = root + '/sessions';
const proof = '1700000000.' + 'a'.repeat(32) + '.' + 'b'.repeat(64);
const fitness = 'https://fitness.vp3.me/';
const endpoint = '/api/phone-location-v1.php';
const errors = [];
let server, browser;
try {
  const [owner] = preparePhoneSite(repo, site, sessions, php);
  const origin = 'http://127.0.0.1:' + await localPort();
  server = spawn(php, ['-d', 'session.save_path=' + sessions, '-d', 'display_errors=0', '-S', origin.slice(7), '-t', site],
    { stdio: ['ignore', 'ignore', 'pipe'] });
  server.stderr.on('data', data => {
    if (/Fatal error|Parse error|Uncaught|Warning:/.test(String(data))) errors.push(String(data));
  });
  for (let i = 0; i < 100; i++) {
    try { if ((await fetch(origin + '/health.txt')).ok) break; } catch {}
    await delay(50);
  }
  async function ownerCall(action, fields = {}) {
    const result = await fetch(origin + '/api/phone-tracking-v1.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', Cookie: 'PHPSESSID=' + owner.session,
        'X-VP3-Working-Attention': owner.binding },
      body: JSON.stringify({ action, request_id: randomUUID(), csrf_token: owner.csrf, ...fields })
    });
    const body = await result.json();
    assert.equal(body.ok, true, action);
    return body;
  }
  const { invite } = await ownerCall('invite');
  const claim = await fetch(origin + endpoint, {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-VP3-Phone': '1' },
    body: JSON.stringify({ action: 'claim', invite, name: 'Meal test phone' })
  });
  const { device } = await claim.json();
  const cookie = claim.headers.getSetCookie().find(v => v.startsWith('vp3_phone_device_v1=')).split(';')[0];
  browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  const mealResponse = (page, action) => page.waitForResponse(response =>
    response.url() === origin + endpoint && response.request().postDataJSON()?.action === action);
  const painted = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  async function phone(width, run) {
    const context = await browser.newContext({ viewport: { width, height: 640 }, isMobile: true, hasTouch: true, serviceWorkers: 'block' });
    await context.addCookies([{ name: 'vp3_phone_device_v1', value: cookie.split('=')[1], domain: '127.0.0.1',
      path: endpoint, httpOnly: true, sameSite: 'Strict' }]);
    const state = { eligible: true, result: { eligible: true, proof }, requests: [], visits: [] };
    // Real pairing, phone app and local API. Never contact Fitness or other external services.
    await context.route('**/*', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.origin !== origin) {
        if (url.href !== fitness || req.method() !== 'GET' || !req.isNavigationRequest()) {
          errors.push('Unexpected external request ' + req.url());
          return route.abort();
        }
        state.visits.push(req.url());
        return route.fulfill({ contentType: 'text/html', body: '<title>Mock Fitness</title>' });
      }
      if (url.pathname !== endpoint || req.method() !== 'POST') return route.continue();
      const data = req.postDataJSON();
      if (data.action === 'camera_status' && state.camera) return route.fulfill({ json: { ok: true, camera: state.camera } });
      if (!['meal_open', 'meal_status'].includes(data.action)) return route.continue();
      state.requests.push(data);
      if (data.action === 'meal_status') return route.fulfill({ json: { ok: true, eligible: state.eligible } });
      if (state.hold) await state.hold;
      if (state.failure) return route.fulfill({ status: 503, json: { ok: false } });
      return route.fulfill({ json: { ok: true, ...state.result } });
    });
    const page = await context.newPage();
    page.on('pageerror', e => errors.push(e.message));
    page.on('filechooser', () => errors.push('Unexpected file chooser in Cloud'));
    page.setDefaultTimeout(8000);
    try {
      await page.goto(origin + '/phone-location.php');
      await run(page, state);
      assert.equal(context.pages().length, 1, 'No popup');
      for (const request of state.requests) assert.deepEqual(request, { action: request.action, device_id: device.id });
    } finally {
      await context.close();
    }
  }

  await phone(320, async (page, state) => {
    await page.waitForFunction(() => document.querySelector('#phone-status').textContent.includes('Waiting for the account owner'));
    assert.equal(await page.locator('#phone-app-meal').isVisible(), false);
    assert.equal(await page.locator('#phone-camera-apps-toggle').isVisible(), false);
    assert.deepEqual(state.requests, []);
  });
  await ownerCall('approve', { device_id: device.id, generation: device.generation, allow_location: false });
  console.log('PASS Pending phones do not check Fitness or offer Upload Meal');

  async function openApps(page) {
    await page.locator('#phone-tab-chat').tap();
    await Promise.all([mealResponse(page, 'meal_status'), page.locator('#phone-apps-toggle').tap()]);
    await painted(page);
  }
  async function openCamera(page) {
    await Promise.all([mealResponse(page, 'meal_status'), page.locator('#phone-app-camera').tap()]);
    await painted(page);
  }
  await phone(320, async (page, state) => {
    state.eligible = false;
    await openApps(page);
    assert.equal(await page.locator('#phone-app-meal').isVisible(), false);
    await openCamera(page);
    assert.equal(await page.locator('#phone-camera-apps-toggle').isVisible(), false);
    assert.equal(await page.locator('#phone-camera-start').isVisible(), true);
    assert.deepEqual(state.requests.map(r => r.action), ['meal_status', 'meal_status']);
  });
  console.log('PASS Unlinked Fitness hides both entries and preserves Camera');

  await phone(360, async (page, state) => {
    await openApps(page);
    const shortcut = page.locator('#phone-app-meal');
    await shortcut.waitFor();
    await page.context().setOffline(true);
    await shortcut.waitFor({ state: 'hidden' });
    assert.equal(await page.evaluate(() => navigator.onLine), false);
    assert.equal(await shortcut.evaluate(el => el.hidden), true, 'Offline resets the cached offer');
    assert.deepEqual(state.requests.map(r => r.action), ['meal_status']);
    assert.deepEqual(state.visits, []);
  });
  console.log('PASS Losing connectivity removes the previously verified shortcut');

  for (const camera of [false, true]) {
    await phone(camera ? 320 : 390, async (page, state) => {
      await openApps(page);
      const button = page.locator(camera ? '#phone-camera-meal' : '#phone-app-meal');
      if (camera) {
        await openCamera(page);
        const toggle = page.getByRole('button', { name: 'Camera actions' });
        await toggle.tap();
        await page.keyboard.press('Escape');
        await button.waitFor({ state: 'hidden' });
        await toggle.tap();
        await page.touchscreen.tap(100, 320);
        await button.waitFor({ state: 'hidden' });
        await toggle.tap();
      }
      assert.equal((await button.innerText()).trim(), 'Upload Meal');
      assert.ok(await button.evaluate(el => {
        const r = el.getBoundingClientRect();
        return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight
          && document.documentElement.scrollWidth <= innerWidth;
      }), 'Meal action fits the phone screen');
      assert.ok(state.requests.every(r => r.action === 'meal_status'), 'Opening the menu does not issue a proof');
      await Promise.all([page.waitForURL(fitness + '#upload-meal/' + proof), button.tap()]);
      assert.deepEqual(state.visits, [fitness], 'Proof stays in fragment');
      assert.equal(state.requests.filter(r => r.action === 'meal_open').length, 1);
    });
  }
  console.log('PASS Both mobile shortcuts recheck once and open Fitness in the same tab without exposing the proof to HTTP');

  for (const problem of ['revoked', 'invalid', 'unavailable']) {
    await phone(360, async (page, state) => {
      await openApps(page);
      const camera = problem !== 'unavailable';
      if (camera) {
        await openCamera(page);
        await page.locator('#phone-camera-apps-toggle').tap();
      }
      if (problem === 'revoked') state.result.eligible = false;
      if (problem === 'invalid') state.result.proof += '?redirect=example';
      if (problem === 'unavailable') state.failure = true;
      const id = camera ? '#phone-camera-meal' : '#phone-app-meal';
      await page.locator(id).tap();
      await page.locator(id + '-status').waitFor();
      assert.equal(await page.locator(id).isVisible(), false);
      assert.deepEqual(state.visits, []);
    });
  }
  console.log('PASS Revoked access, invalid proof and HTTP failure stay in Cloud');

  await phone(390, async (page, state) => {
    await openApps(page);
    await openCamera(page);
    await page.locator('#phone-camera-apps-toggle').tap();
    let release;
    state.hold = new Promise(resolve => { release = resolve; });
    const done = mealResponse(page, 'meal_open');
    await page.locator('#phone-camera-meal').tap();
    state.camera = { state: 'requested', device_id: device.id, session_id: randomUUID(), expires_at: Math.floor(Date.now()/1000) + 60 };
    await page.locator('#phone-camera-decline').waitFor();
    assert.equal(await page.locator('#phone-camera-apps-toggle').isVisible(), false);
    release();
    await (await done).finished();
    await painted(page);
    assert.deepEqual(state.visits, []);
  });
  console.log('PASS A camera request cancels an in-flight meal handoff');
  assert.deepEqual(errors, []);
} finally {
  await browser?.close();
  server?.kill();
  rmSync(root, { recursive: true, force: true });
}
