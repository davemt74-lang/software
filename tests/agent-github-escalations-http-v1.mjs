import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {localPort} from './fixtures/phone-site-v1.mjs';
const source = path.resolve(fileURLToPath(new URL('..', import.meta.url)));
const root = await fs.mkdtemp(path.join(os.tmpdir(), 'vp3-github-escalations-http-'));
const php = process.env.VP3_PHP_BINARY || process.env.PHP_BINARY || 'php';
const env = {...process.env, VP3_PR_HTTP_SOURCE: source, VP3_PR_FIXTURE_ROOT: path.join(root, 'private'), VP3_PR_FIXTURE_DB: path.join(root, 'data.sqlite')};
delete env.VP3_TEST_MYSQL_DSN;
let server, browser, logs = '', checks = 0;
const check = (condition, label) => { assert.ok(condition, label); checks++; };
const fixture = code => execFileSync(php, ['-r', 'require getenv("VP3_PR_HTTP_SOURCE")."/tests/fixtures/agent-github-escalations-http-v1.php";' + code], {env, encoding: 'utf8'});
const sql = query => execFileSync(php, ['-r', '$p=new PDO($argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', 'sqlite:' + env.VP3_PR_FIXTURE_DB, query], {env, encoding: 'utf8'});
const scalar = query => JSON.parse(fixture('$q=$pdo->query(' + JSON.stringify(query) + ');echo json_encode($q->fetchColumn());'));
try {
  for (const dir of ['api', 'includes']) await fs.mkdir(path.join(root, dir));
  for (const name of ['github-workspace.php', 'github-workspace-v1.js', 'github-project-dashboard-v1.js', 'github-ci-insights-v1.js', 'github-releases-v1.js', 'github-release-coordination-v1.js']) await fs.copyFile(path.join(source, name), path.join(root, name));
  await fs.copyFile(path.join(source, 'api/agent-github-v1.php'), path.join(root, 'api/agent-github-v1.php'));
  await fs.writeFile(path.join(root, 'includes/bootstrap.php'), '<?php require getenv("VP3_PR_HTTP_SOURCE")."/tests/fixtures/agent-github-escalations-http-v1.php";');
  for (const name of ['agent-github-specialist-v1.php', 'agent-connection-github-v1.php', 'agent-github-watches-v1.php', 'agent-github-escalations-v1.php', 'agent-operator-owner-github-v1.php', 'main-sidebar.php', 'member-header.php']) {
    await fs.writeFile(path.join(root, 'includes', name), '<?php require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/' + name + '";');
  }
  await fs.writeFile(path.join(root, 'router.php'), `<?php
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    if(str_starts_with($path,'/api/')&&$path!=='/api/agent-github-v1.php'){
      header('Content-Type: application/json');echo '{"ok":true,"items":[],"unread":0,"agents":[]}';return true;
    }
    if(preg_match('~\\.(css|js)$~',$path)){
      $file=realpath(getenv('VP3_PR_HTTP_SOURCE').$path);
      if($file&&str_starts_with($file,getenv('VP3_PR_HTTP_SOURCE').'/')){header('Content-Type: '.(str_ends_with($file,'.css')?'text/css':'text/javascript'));readfile($file);return true;}
    }
    return false;`);
  await fs.writeFile(path.join(root, 'ready.txt'), 'ready');
  const port = await localPort(), base = 'http://127.0.0.1:' + port, route = '/api/agent-github-v1.php';
  server = spawn(php, ['-d', 'display_errors=0', '-S', '127.0.0.1:' + port, '-t', root, path.join(root, 'router.php')], {env, stdio: ['ignore', 'ignore', 'pipe']});
  server.stderr.on('data', bytes => logs += bytes);
  for (let attempt = 0; ; attempt++) {
    try { if ((await fetch(base + '/ready.txt')).ok) break; } catch {}
    if (attempt > 80) throw Error('GitHub escalation fixture did not start');
    await new Promise(resolve => setTimeout(resolve, 50));
  }
  async function call(expected, fields = {}, headers = {}) {
    const response = await fetch(base + route, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-Test-User': '1', ...headers}, body: JSON.stringify({action: 'escalation_state', owner_key: '1', csrf_token: 'pr-fixture-csrf-1', ...fields})});
    const raw = await response.text(); assert.equal(response.status, expected, raw); checks++;
    assert.match(response.headers.get('cache-control'), /no-store/);
    const data = JSON.parse(raw);
    check(data.ok === (expected === 200) && !raw.includes('ghu_') && !raw.includes('+16025550100') && !raw.includes('destination_hash') && !raw.includes('owner_fingerprint'), 'API returns masked owner data and no internal binding material');
    return data;
  }
  let github = (await call(200, {action: 'state'})).state;
  let watch = (await call(200, {action: 'watch_create', repository_id: 1357596172, number: 1008, revision: github.revision})).watch;
  const read = () => call(200);
  const initial = await read();
  check(initial.escalation.available && initial.escalation.policies[0].enabled === false && initial.escalation.policies[0].revision === '', 'Every saved watch starts with an unsaved disabled call policy');
  check(initial.calls.calls.length === 0 && scalar('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1') === 0, 'Reading state never prepares or places a call');
  check(initial.choices.ready && initial.choices.agents.some(item => item.id === 0) && initial.choices.agents.some(item => item.id === 7), 'Actual native choices include explicit Main Agent and owned private Agent');
  check(!initial.choices.agents.some(item => [9, 10, 12].includes(item.id)) && !initial.choices.conversations.some(item => [12, 15, 21].includes(item.id)) && !initial.choices.numbers.some(item => item.id === 2), 'Foreign, shared, Profile and retired routes stay out of choices');
  const selection = {watch_id: watch.id, watch_revision: watch.revision, github_revision: github.revision, selected_agent_id: 7, conversation_id: 11, number_id: 1};
  for (const fields of [
    {action: 'escalation_state', watch_id: watch.id},
    {action: 'escalation_review', ...selection, conversation_id: '11'},
    {action: 'escalation_review', ...selection, selected_agent_id: -1},
    {action: 'escalation_save', watch_id: watch.id, watch_revision: watch.revision, expected_revision: '', enabled: 1},
    {action: 'incident_control', incident_id: 'bad', incident_revision: 'a'.repeat(32), operation: 'acknowledge'},
    {action: 'incident_control', incident_id: 'a'.repeat(32), incident_revision: 'b'.repeat(32), operation: 'snooze', snooze_minutes: 10081},
    {action: 'incident_control', incident_id: 'a'.repeat(32), incident_revision: 'b'.repeat(32), operation: 'resume', snooze_minutes: 60}
  ]) await call(422, fields);
  await call(419, {csrf_token: 'wrong'});
  await call(403, {}, {'X-Test-Participant': '1'});
  await call(409, {action: 'escalation_review', ...selection, watch_revision: 'f'.repeat(32)});
  await call(409, {action: 'escalation_review', ...selection, revision: 'f'.repeat(32)});
  let reviewed = (await call(200, {action: 'escalation_review', ...selection})).review;
  check(reviewed.ready && /^[a-f0-9]{64}$/.test(reviewed.binding_revision) && reviewed.masked_destination === 'Ending in 0100', 'Review uses real phone/recording/Operator binding and only returns a masked destination');
  for (const fields of [{conversation_id: 21}, {conversation_id: 12}, {selected_agent_id: 8}, {number_id: 2}]) {
    check((await call(200, {action: 'escalation_review', ...selection, ...fields})).review.ready === false, 'An invalid private route cannot produce a review token');
  }
  check((await call(200, {action: 'escalation_review', ...selection, selected_agent_id: 0, conversation_id: 14})).review.ready, 'Main Agent zero is a reviewed explicit route, not an automatic fallback');
  const triggers = {failure: true, conflict: true, changes_requested: true, checks_passed: true, merged: true};
  const enable = {...selection, expected_revision: '', enabled: true, importance: 'high', min_priority: 85, triggers};
  await call(409, {action: 'escalation_save', ...enable});
  await call(422, {action: 'escalation_save', ...enable, binding_revision: reviewed.binding_revision, triggers: {...triggers, unknown: true}});
  await call(422, {action: 'escalation_save', ...enable, binding_revision: reviewed.binding_revision, min_priority: 101});
  const off = (await call(200, {action: 'escalation_save', watch_id: watch.id, watch_revision: watch.revision, expected_revision: '', enabled: false, importance: 'high', min_priority: 85, triggers})).saved.policy;
  check(!off.enabled && off.importance === 'high' && off.min_priority === 85, 'Priority and triggers save independently while owner calls remain off');
  await call(409, {action: 'escalation_save', ...enable, binding_revision: reviewed.binding_revision});

  const workspaceResponse = await fetch(base + '/github-workspace.php', {headers: {'X-Test-User': '1'}});
  const workspaceHtml = await workspaceResponse.text();
  check(workspaceResponse.ok && workspaceHtml.includes('</html>') && workspaceHtml.includes('/github-project-dashboard-v1.js?v='), 'Retained escalation fixture serves the complete production shell with its dashboard asset hash');

  const {chromium} = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
  browser = await chromium.launch({headless: true, args: ['--no-sandbox'], executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const context = await browser.newContext({viewport: {width: 1440, height: 1000}, extraHTTPHeaders: {'X-Test-User': '1'}});
  const page = await context.newPage(), errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const rendered = async () => {
    await page.getByText('Current heads observed at', {exact: false}).waitFor({timeout: 30000});
    await page.locator('[data-github-workspace][aria-busy="false"]').waitFor();
  };
  const refresh = async () => { await page.getByRole('button', {name: 'Refresh', exact: true}).click(); await rendered(); };
  await page.goto(base + '/github-workspace.php');
  await page.getByRole('tab', {name: 'Watches & pull requests', exact: true}).click(); await rendered();
  await page.getByRole('button', {name: 'Priority & calls', exact: true}).click();
  const editor = page.locator('[data-github-call-editor]');
  check(!(await editor.getByLabel('Call me about this watch', {exact: true}).isChecked()), 'Opening settings cannot enable a watch');
  check(await editor.getByLabel('Agent', {exact: true}).inputValue() === '', 'New disabled settings do not auto-select a call Agent');
  await editor.getByLabel('Call me about this watch', {exact: true}).check();
  await editor.getByLabel('Agent', {exact: true}).selectOption('7');
  await editor.getByLabel('Private conversation', {exact: true}).selectOption('11');
  await editor.getByLabel('Assigned outbound line', {exact: true}).selectOption('1');
  check(!(await editor.getByRole('button', {name: 'Save call settings', exact: true}).isEnabled()), 'Enabling requires a current route review');
  const triggerNames = ['Failed checks', 'Merge conflicts', 'Requested review changes', 'Checks passed', 'Merged'];
  for (const name of triggerNames) await editor.getByLabel(name, {exact: true}).uncheck();
  check(!(await editor.getByRole('button', {name: 'Review call settings', exact: true}).isEnabled()) && (await editor.textContent()).includes('Choose at least one call trigger.'), 'An enabled policy cannot review or save an empty trigger selection');
  for (const name of triggerNames) await editor.getByLabel(name, {exact: true}).check();
  await editor.getByRole('button', {name: 'Review call settings', exact: true}).focus(); await page.keyboard.press('Enter');
  await editor.getByText('Reviewed call route', {exact: true}).waitFor();
  check((await editor.textContent()).includes('Ending in 0100') && (await editor.textContent()).includes('Release triage') && (await editor.textContent()).includes('independent of the attention threshold'), 'Keyboard review shows the masked destination, exact private Chat and completion rule');
  check(scalar('SELECT enabled FROM agent_github_escalation_policies_v1') === 0 && scalar('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1') === 0, 'Review is read-only and cannot enroll or dispatch');
  await editor.getByLabel('Minimum attention priority (0–100)', {exact: true}).fill('86');
  check(!(await editor.getByRole('button', {name: 'Save call settings', exact: true}).isEnabled()), 'Editing any reviewed setting invalidates its review');
  await editor.getByLabel('Minimum attention priority (0–100)', {exact: true}).fill('85');
  await editor.getByRole('button', {name: 'Review call settings', exact: true}).click(); await editor.getByText('Reviewed call route', {exact: true}).waitFor();
  await editor.getByRole('button', {name: 'Save call settings', exact: true}).click(); await rendered();
  check((await read()).escalation.policies[0].enabled === true && scalar('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1') === 0, 'Explicit reviewed save enrolls this watch without fabricating a call');
  await editor.getByLabel('Importance', {exact: true}).selectOption('critical'); await refresh();
  check(await editor.getByLabel('Importance', {exact: true}).inputValue() === 'critical', 'Page refresh preserves an unsaved settings draft');
  let releaseReview, sawReview, delayedReview = false;
  const reviewGate = new Promise(resolve => releaseReview = resolve), reviewStarted = new Promise(resolve => sawReview = resolve);
  await page.route('**/api/agent-github-v1.php', async intercepted => {
    if (!delayedReview && intercepted.request().postDataJSON().action === 'escalation_review') {
      delayedReview = true; const response = await intercepted.fetch(); sawReview(); await reviewGate; await intercepted.fulfill({response}); return;
    }
    await intercepted.continue();
  });
  await editor.getByRole('button', {name: 'Review call settings', exact: true}).click(); await reviewStarted;
  await page.evaluate(() => { Object.defineProperty(document, 'hidden', {configurable: true, value: true}); document.dispatchEvent(new Event('visibilitychange')); });
  const activeBeforeRouteChange = (await read()).escalation.policies[0];
  sql('UPDATE phone_operator_owner_preferences_v1 SET revision=revision+1 WHERE owner_user_id=1');
  await call(409, {action: 'escalation_save', ...enable, expected_revision: activeBeforeRouteChange.revision, binding_revision: reviewed.binding_revision});
  await page.evaluate(() => { Object.defineProperty(document, 'hidden', {configurable: true, value: false}); document.dispatchEvent(new Event('visibilitychange')); });
  releaseReview(); await rendered(); await page.unroute('**/api/agent-github-v1.php');
  check((await editor.textContent()).includes('Saved settings or access changed') && !(await editor.getByRole('button', {name: 'Save call settings', exact: true}).isEnabled()), 'A changed owner route invalidates stale consent and preserves the draft for review');
  check(await editor.getByText('Reviewed call route', {exact: true}).count() === 0, 'A late review response after hiding the page cannot restore an obsolete phone binding');
  await editor.getByRole('button', {name: 'Reload saved settings', exact: true}).click();
  check(await editor.getByLabel('Importance', {exact: true}).inputValue() === 'high', 'Explicit reload restores the current saved settings');
  await editor.getByRole('button', {name: 'Review call settings', exact: true}).click(); await editor.getByText('Reviewed call route', {exact: true}).waitFor();
  let saves = 0, dropped = false;
  await page.route('**/api/agent-github-v1.php', async intercepted => {
    if (intercepted.request().postDataJSON().action === 'escalation_save') {
      saves++;
      if (!dropped) { dropped = true; await intercepted.fetch(); await intercepted.abort('failed'); return; }
    }
    await intercepted.continue();
  });
  await editor.getByRole('button', {name: 'Save call settings', exact: true}).click(); await rendered();
  check(saves === 1 && (await page.locator('[data-github-escalation-message]').textContent()).includes('response was interrupted') && (await read()).escalation.policies[0].needs_review === false, 'Lost save response rereads the committed policy without an automatic retry');
  await page.unroute('**/api/agent-github-v1.php');

  const observed = JSON.parse(fixture('echo json_encode(github_escalation_fixture_observe_v1(' + JSON.stringify(watch.id) + '));'));
  check(observed.updated === 1 && scalar('SELECT COUNT(*) FROM phone_agent_github_call_requests_v1') === 0, 'Real watch observation creates an incident without preparing a phone request');
  await refresh();
  let incident = (await read()).escalation.incidents[0];
  const activity = page.locator('[data-incident-id="' + incident.id + '"]');
  check(incident.priority.score === 85 && incident.call_readiness.state === 'ready' && (await activity.textContent()).includes('Priority 85/100'), 'Real priority reasons and local readiness render without claiming a scheduled call');
  await activity.getByRole('button', {name: 'Acknowledge', exact: true}).click(); await rendered();
  check((await read()).escalation.incidents[0].acknowledged_epoch > 0, 'Acknowledgement persists on the owner incident');
  await call(409, {action: 'incident_control', incident_id: incident.id, incident_revision: incident.revision, operation: 'snooze', snooze_minutes: 60});
  await activity.getByRole('button', {name: 'Resume incident', exact: true}).click(); await rendered();
  await activity.getByRole('button', {name: 'Snooze', exact: true}).click(); await rendered();
  incident = (await read()).escalation.incidents[0];
  check(incident.snooze_until > Math.floor(Date.now() / 1000) && incident.acknowledged_epoch === 0, 'Snooze replaces acknowledgement and reports an actual stored deadline');
  await call(404, {action: 'incident_control', owner_key: '3', csrf_token: 'pr-fixture-csrf-3', incident_id: incident.id, incident_revision: incident.revision, operation: 'resume'}, {'X-Test-User': '3'});
  await activity.getByRole('button', {name: 'Resume incident', exact: true}).click(); await rendered();
  const prepared = JSON.parse(fixture('$s=vp3_github_escalation_source_v1($pdo,1,' + JSON.stringify(incident.id) + ',time());echo json_encode(vp3_operator_owner_github_prepare_v1($pdo,$s,time()));'));
  check(prepared.state === 'prepared', 'Fixture prepares an actual native occurrence from the reviewed incident');
  await refresh();
  check((await activity.textContent()).includes('Prepared; not yet submitted') && !(await activity.textContent()).includes('Carrier accepted the call'), 'Prepared requests do not claim carrier acceptance');
  // A native receipt is independent of the incident acknowledgement and the Chat delivery receipt.
  fixture('$r=vp3_operator_owner_github_row_v1($pdo,1,' + JSON.stringify(prepared.request_id) + ');$pdo->prepare("UPDATE phone_operator_occurrences_v1 SET state=\'uncertain\',reason=\'carrier_uncertain\' WHERE owner_user_id=1 AND event_id=?")->execute([$r["event_id"]]);vp3_operator_owner_github_sync_v1($pdo,1,(int)$r["event_id"],(int)$r["start_epoch"],time());');
  await refresh();
  check((await activity.textContent()).includes('Carrier acceptance is uncertain') && (await activity.textContent()).includes('awaiting delivery confirmation'), 'Uncertain native outcome remains uncertain and does not invent Chat delivery');
  await activity.getByRole('button', {name: 'Acknowledge', exact: true}).click(); await rendered();
  check((await read()).escalation.incidents[0].call.state === 'uncertain', 'Incident controls do not rewrite native carrier receipts');

  await page.route('**/api/agent-github-v1.php', async intercepted => {
    if (intercepted.request().postDataJSON().action === 'escalation_state') { await intercepted.fulfill({status: 503, contentType: 'application/json', body: JSON.stringify({ok: false, error: 'Fixture monitoring failure', clear: false})}); return; }
    await intercepted.continue();
  });
  await refresh();
  check(await page.locator('[data-github-incidents]').getAttribute('data-stale') === 'true' && !(await editor.getByRole('button', {name: 'Save call settings', exact: true}).isEnabled()), 'Failed call-state refresh labels cached activity and blocks stale enrollment');
  check(await page.locator('[data-github-watch-health]').getAttribute('data-state') === 'healthy', 'Call-state failure preserves independently verified watch worker health');
  await page.unroute('**/api/agent-github-v1.php'); await refresh();
  await editor.getByRole('button', {name: 'Reload saved settings', exact: true}).click();
  await page.setViewportSize({width: 390, height: 844});
  await page.waitForFunction(() => document.querySelector('#chatSidebar').getBoundingClientRect().right <= 0);
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Call settings and activity fit a phone viewport');
  check(await page.evaluate(() => [...document.querySelector('[data-github-workspace]').querySelectorAll('*')].every(element => !(element.scrollHeight > element.clientHeight + 1 && ['auto', 'scroll'].includes(getComputedStyle(element).overflowY)))), 'Call settings add no nested scrolling');
  await editor.scrollIntoViewIfNeeded(); await page.screenshot({path: path.join(root, 'github-escalations-mobile.png'), fullPage: true});
  await page.setViewportSize({width: 1440, height: 1000}); await editor.scrollIntoViewIfNeeded(); await page.screenshot({path: path.join(root, 'github-escalations-desktop.png'), fullPage: true});

  // Disconnect clears private source facts; disabling still uses only the owner's revisions.
  sql("UPDATE agent_connections_v1 SET status='disconnected' WHERE owner_user_id=1 AND provider='github'");
  await page.getByRole('button', {name: 'Refresh', exact: true}).click();
  await page.getByText('Connect GitHub and choose repositories in Connections.', {exact: true}).waitFor();
  await page.locator('[data-github-workspace][aria-busy="false"]').waitFor();
  check(!(await page.locator('[data-github-incidents]').textContent()).includes('aaaaaaaaaaaa') && !(await page.locator('[data-github-watches]').textContent()).includes('davemt74-lang/software'), 'Access withdrawal removes private source titles and heads immediately');
  await page.getByRole('button', {name: 'Priority & calls', exact: true}).click();
  await editor.getByLabel('Call me about this watch', {exact: true}).uncheck();
  await editor.getByRole('button', {name: 'Save call settings', exact: true}).click();
  await page.locator('[data-github-workspace][aria-busy="false"]').waitFor();
  check((await read()).escalation.policies[0].enabled === false, 'The owner can turn calls off after disconnect without a new route or grant');
  check((await read()).calls.calls[0].state === 'uncertain', 'Disconnect and disabling retain actual uncertain native history');
  check(errors.length === 0, 'Full journey has no uncaught browser errors: ' + errors.join('; '));
  sql('DROP TABLE agent_github_escalation_policies_v1');
  const absent = await read();
  check(absent.escalation.available === false && absent.choices.ready === false, 'Missing upgrade gives explicit unavailability without repairing schema from a request');
  check((await call(200, {action: 'watches'})).monitoring.available, 'A missing escalation upgrade preserves normal saved watch browsing');
  console.log('PASS GitHub escalation HTTP/browser: ' + checks + ' checks; screenshots ' + root);
} catch (error) {
  await fs.writeFile(path.join(root, 'server.log'), logs);
  if (browser) for (const context of browser.contexts()) for (const page of context.pages()) {
    await page.screenshot({path: path.join(root, 'failure.png'), fullPage: true}).catch(() => {});
    await fs.writeFile(path.join(root, 'failure.html'), await page.content()).catch(() => {});
  }
  console.error('Fixture: ' + root + '\n' + logs.slice(-6000)); throw error;
} finally {
  await browser?.close(); server?.kill('SIGTERM');
}
