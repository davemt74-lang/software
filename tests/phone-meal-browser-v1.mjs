import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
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
const fourbag = 'https://fourbag.com/';
const app = (page,name) => page.locator('#phone-home-grid [data-app='+name+']');
const shutter = fitness + '?camera=meal';
const tile = page => page.locator('#phone-home-grid [data-app=meal]');
const dock = page => page.locator('#phone-app-dock [data-phone-meal]');
const endpoint = '/api/phone-location-v1.php';
const errors = [];
let server, browser;
try {
  const [owner] = preparePhoneSite(repo, site, sessions, php);
  // A synthetic identity-only grant. The new route uses Cloud's real signed handoff.
  execFileSync(php, ['-r', `
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("CREATE TABLE user_connected_sites (id INTEGER PRIMARY KEY,user_id INTEGER,app_key TEXT,client_id TEXT,status TEXT,metadata_json TEXT);
      INSERT INTO user_connected_sites VALUES (1,1,'fitness','fitness','active',NULL);
      CREATE TABLE vp3_fourbag_v33(owner_id INTEGER PRIMARY KEY, link_state TEXT, created_at INTEGER);
      INSERT INTO vp3_fourbag_v33 VALUES(1,'linked',".time().")");
  `, root + '/data.sqlite']);
  function setLinks(fit, game) {
    execFileSync(php,['-r',`
      $db=new PDO('sqlite:'.$argv[1]);
      $db->prepare("UPDATE user_connected_sites SET status=? WHERE user_id=1")->execute([$argv[2]]);
      $db->prepare("UPDATE vp3_fourbag_v33 SET link_state=? WHERE owner_id=1")->execute([$argv[3]]);
    `,root+'/data.sqlite',fit?'active':'disconnected',game?'linked':'paused']);
  }
  const origin = 'http://127.0.0.1:' + await localPort();
  server = spawn(php, ['-d', 'session.save_path=' + sessions, '-d', 'display_errors=0', '-S', origin.slice(7), '-t', site],
    { stdio: ['ignore', 'ignore', 'pipe'], env: { ...process.env, VP3_FITNESS_CLIENT_SECRET: randomUUID() } });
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
  async function claimPhone(name) {
    const { invite } = await ownerCall('invite');
    const claim = await fetch(origin + endpoint, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-VP3-Phone': '1' },
      body: JSON.stringify({ action: 'claim', invite, name })
    });
    const { device } = await claim.json();
    const cookie = claim.headers.getSetCookie().find(v => v.startsWith('vp3_phone_device_v1=')).split(';')[0];
    return {device,cookie};
  }
  const ownerPhone = await claimPhone('My phone');
  const { device } = ownerPhone;
  browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH });
  const mealResponse = (page, action) => page.waitForResponse(response =>
    response.url() === origin + endpoint && response.request().postDataJSON()?.action === action);
  const painted = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  // Replay a real status result within each pairing generation, avoiding unrelated background
  // polling on PHP's single-threaded test server while it handles the signed meal requests.
  const statusByDevice=new Map();
  async function phone(width, run, { pair=ownerPhone, live=false }={}) {
    if(!statusByDevice.has(pair.device.id)){
      const reply=await fetch(origin+endpoint,{
        method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:pair.cookie},
        body:JSON.stringify({action:'status'})
      });
      const status=await reply.json();
      assert.equal(status.device.id,pair.device.id);
      statusByDevice.set(pair.device.id,status);
    }
    const context = await browser.newContext({ viewport: { width, height: width === 390 ? 844 : 640 }, isMobile: true, hasTouch: true, serviceWorkers: 'block', timezoneId: 'America/Phoenix' });
    await context.addCookies([{ name: 'vp3_phone_device_v1', value: pair.cookie.split('=')[1], domain: '127.0.0.1',
      path: endpoint, httpOnly: true, sameSite: 'Strict' }]);
    const state = { checks: [], eligible: true, result: { eligible: true, proof }, requests: [], visits: [] };
    // Real pairing, phone app and local API. Never contact Fitness or other external services.
    await context.route(url=>url.origin!==origin||url.pathname===endpoint, async route => {
      const req = route.request(), url = new URL(req.url());
      if (/\d{10}\.[a-f0-9]{32}\.[a-f0-9]{64}/.test(req.url() + JSON.stringify(req.headers()) + (req.postData() || ''))) {
        errors.push('A proof reached HTTP');
        return route.abort();
      }
      if (url.origin !== origin) {
        if (![fitness,shutter,fourbag].includes(url.href) || req.method() !== 'GET' || !req.isNavigationRequest()) {
          errors.push('Unexpected external request ' + req.url());
          return route.abort();
        }
        assert.equal(req.headers().cookie,undefined);
        assert.equal(req.headers().authorization,undefined);
        state.visits.push(req.url());
        return route.fulfill({ contentType: 'text/html', body: '<title>Mock Fitness</title>' });
      }
      if (url.pathname !== endpoint || req.method() !== 'POST') return route.continue();
      const data = req.postDataJSON();
      if (data.action === 'connected_apps') {
        state.checks.push(data);
        if (live) return route.continue();
        return route.fulfill({json:{ok:true,fitness:true,fourbag:false,eligible:true}});
      }
      if (data.action === 'status') return route.fulfill({json:statusByDevice.get(pair.device.id)});
      if (data.action === 'camera_status') return route.fulfill({json:{ok:true,camera:state.camera||null}});
      if (data.action === 'chat_status') return route.fulfill({json:{ok:true,turns:[]}});
      if (['dashboard_home','push_switch','task_list_resume'].includes(data.action)) return route.fulfill({json:{ok:true}});
      if (!['meal_open', 'meal_status'].includes(data.action)) return route.continue();
      state.requests.push(data);
      if (live) {
        const response = await route.fetch();
        state.receipt = await response.json();
        return route.fulfill({response});
      }
      if (data.action === 'meal_status') return route.fulfill({ json: { ok: true, eligible: state.eligible } });
      if (state.hold) await state.hold;
      if (state.failure) return route.fulfill({ status: 503, json: { ok: false } });
      return route.fulfill({ json: { ok: true, ...state.result } });
    });
    const page = await context.newPage();
    page.on('pageerror', e => errors.push(e.message));
    await page.addInitScript(() => {
      if (navigator.mediaDevices) navigator.mediaDevices.getUserMedia=()=>{throw new Error('Unexpected media capture in Cloud');};
    });
    page.on('filechooser', () => errors.push('Unexpected file chooser in Cloud'));
    page.setDefaultTimeout(12000);
    page.setDefaultNavigationTimeout(45000);
    try {
      await page.goto(origin + '/phone-location.php', { waitUntil: 'domcontentloaded' });
      await run(page, state);
      assert.equal(context.pages().length, 1, 'No popup');
      for (const request of [...state.requests,...state.checks]) assert.deepEqual(request, { action: request.action, device_id: pair.device.id });
    } finally {
      await context.close();
    }
  }

  await phone(320, async (page, state) => {
    await page.waitForFunction(() => document.querySelector('#phone-status').textContent.includes('Waiting for the account owner'));
    assert.equal(await tile(page).isVisible(), false);
    assert.equal(await dock(page).isVisible(), false);
    assert.deepEqual(state.checks,[]);
    assert.equal(await page.locator('#phone-app-meal').isVisible(), false);
    assert.equal(await page.locator('#phone-camera-apps-toggle').isVisible(), false);
    assert.deepEqual(state.requests, []);
  });
  await ownerCall('approve', { device_id: device.id, generation: device.generation, allow_location: false, role: 'owner' });
  statusByDevice.delete(device.id);
  console.log('PASS Pending phones do not check Fitness or offer Upload Meal');

  for (const role of ['guest','device']) {
    const pair=await claimPhone('Other phone');
    await ownerCall('approve',{device_id:pair.device.id,generation:pair.device.generation,allow_location:false,role});
    await phone(320,async(page,state)=>{
      await page.locator('#phone-home').waitFor();
      assert.equal(await tile(page).isVisible(),false);
      assert.equal(await dock(page).isVisible(),false);
      assert.equal(await app(page,'fitness').isVisible(),false);
      assert.equal(await app(page,'fourbag').isVisible(),false);
      assert.deepEqual(state.checks,[]);
      assert.deepEqual(state.requests,[]);
    },{pair,live:true});
  }
  console.log('PASS Guest and device pairings do not offer Meal Photo');

  for(const width of [390,320]){
    await phone(width,async(page,state)=>{
      await tile(page).waitFor();
      await dock(page).waitFor();
      await app(page,'fitness').waitFor();
      await app(page,'fourbag').waitFor();
      await painted(page);
      assert.equal(await app(page,'fitness').getAttribute('aria-label'),'VP3 Fitness');
      assert.equal(await app(page,'fourbag').getAttribute('aria-label'),'Fourbag');
      assert.ok(state.checks.length>0);
      assert.equal(await page.locator('#phone-tabs').isVisible(),false);
      assert.equal(await page.locator('#phone-apps-toggle').isVisible(),false);
      assert.equal(await page.locator('#phone-camera').isVisible(),false);
      assert.equal(await page.locator('#phone-app-settings').isVisible(),false);
      assert.equal(await tile(page).getAttribute('aria-label'),'Meal Photo');
      await tile(page).locator('svg').waitFor();
      for(const target of [tile(page),dock(page),app(page,'fitness'),app(page,'fourbag')]){
        await target.waitFor();
        const box=await target.boundingBox();
        assert.ok(box && box.x>=0 && box.x+box.width<=width+1 && box.width>=40 && box.height>=40,
          'Reachable Meal Photo controls at '+width+'px');
      }
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth),width);
      if(process.env.VP3_PHONE_SCREENSHOTS){
        mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});
        await page.screenshot({path:process.env.VP3_PHONE_SCREENSHOTS+'/meal-home-'+width+'.png'});
      }
      assert.deepEqual(state.requests,[],'No implicit proof or camera launch');
      assert.deepEqual(state.visits,[]);
      const [response]=await Promise.all([mealResponse(page,'meal_open'),(width===390?tile(page):dock(page)).tap()]);
      assert.equal(response.status(),200);
      const actual=state.receipt;
      assert.equal(actual.eligible,true);
      assert.match(actual.proof,/^\d{10}\.[a-f0-9]{32}\.[a-f0-9]{64}$/);
      await page.waitForURL(shutter+'#upload-meal/'+actual.proof);
      assert.deepEqual(state.requests.map(r=>r.action),['meal_open']);
      assert.deepEqual(state.visits,[shutter],'Only the camera intent appears on the wire');
    },{live:true});
  }
  console.log('PASS Owner Home and dock launch Meal Photo on tap only, with the signed proof confined to the fragment');

  for(const [visible,hidden,destination] of [['fitness','fourbag',fitness],['fourbag','fitness',fourbag]]){
    setLinks(visible==='fitness',visible==='fourbag');
    await phone(390,async(page,state)=>{
      await app(page,visible).waitFor();
      assert.equal(await app(page,hidden).isVisible(),false);
      assert.deepEqual(state.visits,[]);
      await Promise.all([page.waitForURL(destination),app(page,visible).tap()]);
      assert.deepEqual(state.visits,[destination],'Direct app has no proof, token or account id');
      assert.deepEqual(state.requests,[]);
    },{live:true});
  }
  setLinks(false,false);
  console.log('PASS Independently linked Fitness and Fourbag launch from Home without credentials');

  for(const problem of ['unlinked','revoked','invalid','unavailable']){
    await phone(360,async(page,state)=>{
      if(problem==='revoked')state.result.eligible=false;
      if(problem==='invalid')state.result.proof+='?redirect=example';
      if(problem==='unavailable')state.failure=true;
      await tile(page).tap();
      await page.locator('#phone-meal-help').waitFor();
      assert.match(await page.locator('#phone-meal-connect').getAttribute('href'),/connections\.php\?app=fitness#connections-app-fitness$/);
      assert.deepEqual(state.requests.map(r=>r.action),problem==='unlinked'?[]:['meal_open']);
      if(problem==='unlinked'){
        assert.equal(await app(page,'fitness').isVisible(),false);
        assert.equal(await app(page,'fourbag').isVisible(),false);
      }
      assert.deepEqual(state.visits,[]);
    },{live:problem==='unlinked'});
  }
  console.log('PASS Denied, unavailable and stale meal access stay on VP3 Phone and offer setup');

  async function openApps(page) {
    await page.locator('#phone-home-grid [data-app=chat]').tap();
    assert.equal(await page.locator('#phone-tabs').isVisible(),false);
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
