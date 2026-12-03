import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {localPort} from './fixtures/phone-site-v1.mjs';
const source = path.resolve(fileURLToPath(new URL('..', import.meta.url)));
const root = await fs.mkdtemp(path.join(os.tmpdir(), 'vp3-github-watches-http-'));
const php = process.env.VP3_PHP_BINARY || process.env.PHP_BINARY || 'php';
const env = {...process.env, VP3_PR_HTTP_SOURCE: source, VP3_PR_FIXTURE_ROOT: path.join(root, 'private'), VP3_PR_FIXTURE_DB: path.join(root, 'data.sqlite')};
delete env.VP3_TEST_MYSQL_DSN;
let server, browser, logs = '', checks = 0;
const check = (condition, label) => { assert.ok(condition, label); checks++; };
const sql = query => execFileSync(php, ['-r', '$p=new PDO($argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);', 'sqlite:' + env.VP3_PR_FIXTURE_DB, query], {env, encoding: 'utf8'});
const fixture = code => execFileSync(php, ['-r', 'require getenv("VP3_PR_HTTP_SOURCE")."/tests/fixtures/agent-github-watches-http-v1.php";' + code], {env, encoding: 'utf8'});
try {
  for (const dir of ['api', 'includes', 'admin']) await fs.mkdir(path.join(root, dir));
  for (const name of ['github-workspace.php', 'github-workspace-v1.js', 'github-project-dashboard-v1.js', 'github-ci-insights-v1.js', 'github-releases-v1.js', 'github-release-coordination-v1.js', 'github-watch-worker.php']) await fs.copyFile(path.join(source, name), path.join(root, name));
  await fs.copyFile(path.join(source, 'api/agent-github-v1.php'), path.join(root, 'api/agent-github-v1.php'));
  await fs.writeFile(path.join(root, 'includes/bootstrap.php'), '<?php require getenv("VP3_PR_HTTP_SOURCE")."/tests/fixtures/agent-github-watches-http-v1.php";');
  for (const name of ['agent-github-specialist-v1.php', 'agent-connection-github-v1.php', 'agent-github-watches-v1.php', 'agent-github-escalations-v1.php', 'agent-operator-owner-github-v1.php', 'agent-github-webhooks-v1.php', 'main-sidebar.php', 'member-header.php']) {
    await fs.writeFile(path.join(root, 'includes', name), '<?php require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/' + name + '";');
  }
  // This retained fixture predates Chat watch storage and uses a legacy catch-up
  // test double that conflicts with the full Chat helper graph. Use the real
  // readiness guard; upgraded cards have actual-controller and native coverage.
  await fs.writeFile(path.join(root, 'includes/chat-github-watches-v1.php'), '<?php require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/chat-github-watches-schema-v1.php"; if(vp3_chat_github_watches_ready_v1(db())) require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/chat-github-watches-v1.php";');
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
  const port = await localPort(), base = 'http://127.0.0.1:' + port;
  server = spawn(php, ['-d', 'display_errors=0', '-S', '127.0.0.1:' + port, '-t', root, path.join(root, 'router.php')], {env, stdio: ['ignore', 'ignore', 'pipe']});
  server.stderr.on('data', bytes => logs += bytes);
  for (let attempt = 0; ; attempt++) {
    try { if ((await fetch(base + '/ready.txt')).ok) break; } catch {}
    if (attempt > 80) throw Error('GitHub watch fixture did not start');
    await new Promise(resolve => setTimeout(resolve, 50));
  }
  const route = '/api/agent-github-v1.php';
  async function call(expected, fields = {}, headers = {}) {
    const response = await fetch(base + route, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-Test-User': '3', ...headers}, body: JSON.stringify({action: 'state', owner_key: '3', csrf_token: 'pr-fixture-csrf-3', ...fields})});
    const text = await response.text(); assert.equal(response.status, expected, text); checks++;
    assert.match(response.headers.get('cache-control'), /no-store/); const data = JSON.parse(text);
    check(data.ok === (expected === 200) && !text.includes('ghu_') && !text.includes('SECRET PROVIDER BODY'), 'Response retains private no-store, bounded provider errors');
    return data;
  }
  let revision = (await call(200)).state.revision;
  let monitor = (await call(200, {action: 'watches'})).monitoring;
  check(monitor.available && monitor.watches.length === 0 && monitor.health.state === 'unobserved', 'No worker run is honestly unobserved');
  for (const fields of [
    {action: 'watch_create', repository_id: '1357596172', number: 1008, revision},
    {action: 'watch_create', repository_id: 1357596172, number: 2147483648, revision},
    {action: 'watch_control', watch_id: 'bad', watch_revision: 'a'.repeat(32), operation: 'pause'},
    {action: 'watch_control', watch_id: 'a'.repeat(32), watch_revision: 'a'.repeat(32), operation: 'delete'},
    {action: 'watches', number: 1008}
  ]) await call(422, fields);
  await call(419, {action: 'watches', csrf_token: 'wrong'});
  await call(403, {action: 'watches'}, {'X-Test-Participant': '1'});
  await call(409, {action: 'watch_create', repository_id: 1357596172, number: 1008, revision: 'f'.repeat(32)});
  await call(403, {action: 'watch_create', repository_id: 77, number: 1008, revision});
  let watch = (await call(200, {action: 'watch_create', repository_id: 1357596172, number: 1008, revision})).watch;
  const same = (await call(200, {action: 'watch_create', repository_id: 1357596172, number: 1008, revision})).watch;
  check(watch.id === same.id && same.status === 'active', 'Repeated creation uses one durable watch');
  await call(404, {action: 'watch_control', owner_key: '1', csrf_token: 'pr-fixture-csrf-1', watch_id: watch.id, watch_revision: watch.revision, operation: 'stop'}, {'X-Test-User': '1'});
  check((await call(200, {action: 'watches', owner_key: '1', csrf_token: 'pr-fixture-csrf-1'}, {'X-Test-User': '1'})).monitoring.watches.length === 0, 'Saved watches stay private to their owner');
  const oldRevision = watch.revision;
  watch = (await call(200, {action: 'watch_control', watch_id: watch.id, watch_revision: watch.revision, operation: 'pause'})).watch;
  check(watch.status === 'paused', 'Pause is saved on the server');
  await call(409, {action: 'watch_control', watch_id: watch.id, watch_revision: oldRevision, operation: 'resume', revision});
  check((await call(200, {action: 'watch_create', repository_id: 1357596172, number: 1008, revision})).watch.status === 'paused', 'Replayed creation cannot silently resume a paused watch');
  watch = (await call(200, {action: 'watch_control', watch_id: watch.id, watch_revision: watch.revision, operation: 'resume', revision})).watch;
  const preview = JSON.parse(execFileSync(php, [path.join(root, 'github-watch-worker.php'), '--preview'], {env, encoding: 'utf8'}));
  check(preview.read_only === true && preview.due === 1, 'CLI preview reports due work without changing monitor health');
  check((await call(200, {action: 'watches'})).monitoring.health.state === 'unobserved', 'Preview cannot pretend the worker is running');
  const tick = JSON.parse(execFileSync(php, [path.join(root, 'github-watch-worker.php'), '--once'], {env, encoding: 'utf8'}));
  check(tick.updated === 1, 'Actual server worker checks a watch before any browser is opened');
  check(!Object.hasOwn(tick, 'chat_cards'), 'A worker without the Chat watch upgrade does not run card projection');
  monitor = (await call(200, {action: 'watches'})).monitoring;
  check(monitor.health.state === 'healthy' && monitor.watches[0].last_success_epoch > 0 && monitor.watches[0].record.state === 'running', 'Worker result and truthful health persist across independent requests');

  const workspaceResponse = await fetch(base + '/github-workspace.php', {headers: {'X-Test-User': '3'}});
  const workspaceHtml = await workspaceResponse.text();
  check(workspaceResponse.ok && workspaceHtml.includes('</html>') && workspaceHtml.includes('/github-project-dashboard-v1.js?v='), 'Retained watch fixture serves the complete production shell with its dashboard asset hash');

  const {chromium} = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
  browser = await chromium.launch({headless: true, args: ['--no-sandbox'], executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const context = await browser.newContext({viewport: {width: 1440, height: 950}, extraHTTPHeaders: {'X-Test-User': '3'}});
  const page = await context.newPage(), errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const rendered = async () => {
    await page.getByText('Current heads observed at', {exact: false}).waitFor({timeout: 30000});
    await page.locator('[data-github-workspace][aria-busy="false"]').waitFor();
  };
  await page.goto(base + '/github-workspace.php');
  await page.getByRole('tab', {name: 'Watches & pull requests', exact: true}).click(); await rendered();
  check(await page.locator('[data-member-header]').count() === 1 && await page.locator('#chatSidebar').count() === 1, 'Real member header and sidebar are preserved');
  check(await page.locator('[data-watch-id]').count() === 1, 'Saved watch renders with current check evidence');
  for (const failedAction of ['state', 'watches']) {
    await page.route('**/api/agent-github-v1.php', async intercepted => {
      if (intercepted.request().postDataJSON().action === failedAction) {
        await intercepted.fulfill({status: 503, contentType: 'application/json', body: JSON.stringify({ok: false, error: 'Monitoring fixture unavailable.', clear: false})}); return;
      }
      await intercepted.continue();
    });
    await page.getByRole('button', {name: 'Refresh', exact: true}).click();
    await page.locator('[data-github-watch-health][data-state="unavailable"]').waitFor();
    check(await page.locator('[data-github-watches][data-stale="true"] [data-watch-id]').count() === 1
      && /could not be verified/.test(await page.locator('.github-watch-health').textContent()), 'Failed ' + failedAction + ' refresh labels cached observations and removes the previous healthy claim');
    await page.unroute('**/api/agent-github-v1.php');
    await page.getByRole('button', {name: 'Refresh', exact: true}).click(); await rendered();
    check(await page.locator('[data-github-watch-health]').getAttribute('data-state') === 'healthy'
      && await page.locator('[data-github-watches]').getAttribute('data-stale') === 'false', 'A successful ' + failedAction + ' retry restores verified monitoring health');
  }
  await page.getByRole('button', {name: 'Pause page refresh', exact: true}).click();
  check((await call(200, {action: 'watches'})).monitoring.watches[0].status === 'active', 'Pausing page refresh never pauses durable monitoring');
  await page.getByRole('button', {name: 'Pause watch', exact: true}).click();
  await page.locator('[data-watch-status="paused"]').waitFor();
  check(await page.getByRole('button', {name: 'Resume page refresh', exact: true}).count() === 1, 'Watch mutations work while page refresh is paused');
  await page.getByRole('button', {name: 'Resume watch', exact: true}).focus(); await page.keyboard.press('Enter');
  await page.locator('[data-watch-status="active"]').waitFor();
  check((await call(200, {action: 'watches'})).monitoring.watches[0].status === 'active', 'Keyboard resume persists with current authority');
  await page.getByRole('button', {name: 'Resume page refresh', exact: true}).click(); await rendered();
  await page.getByRole('button', {name: 'Watch PR #1011', exact: true}).click();
  await page.waitForFunction(() => document.querySelectorAll('[data-watch-id]').length === 2);
  check((await call(200, {action: 'watches'})).monitoring.watches.length === 2, 'Per-PR Watch control creates a second durable watch');

  // The server commits the pause; the connection is then lost before the browser sees its response.
  let dropped = false, delayedRead = false;
  await page.route('**/api/agent-github-v1.php', async intercepted => {
    const payload = intercepted.request().postDataJSON();
    if (!dropped && payload.action === 'watch_control' && payload.operation === 'pause') {
      dropped = true; await intercepted.fetch(); await intercepted.abort('failed'); return;
    }
    // Keep the recovery read in flight long enough to exercise fixture teardown ordering.
    if (dropped && payload.action === 'list' && !delayedRead) {
      delayedRead = true; await new Promise(resolve => setTimeout(resolve, 250));
    }
    await intercepted.continue();
  });
  const firstCard = page.locator('[data-watch-id="' + watch.id + '"]');
  await firstCard.getByRole('button', {name: 'Pause watch', exact: true}).click();
  await page.locator('[data-watch-id="' + watch.id + '"][data-watch-status="paused"]').waitFor();
  check(dropped && /response was interrupted/.test(await page.locator('[data-github-watch-message]').textContent()), 'Lost save response recovers current persisted state and explains uncertainty');
  // A paused card arrives before the rest of the refresh. Do not remove its active route.
  await rendered();
  check(delayedRead, 'Interrupted-save recovery completes its delayed native read before fixture teardown');
  await page.unroute('**/api/agent-github-v1.php');
  check((await call(200, {action: 'watches'})).monitoring.watches.length === 2, 'Interrupted response causes no duplicate watch');

  // A provider outage cannot hide already saved watch controls or invent healthy observations.
  await page.setExtraHTTPHeaders({'X-Test-User': '3', 'X-Test-Scenario': 'outage'});
  const unavailable = page.waitForResponse(response => response.url().endsWith(route) && response.status() === 503);
  await page.getByRole('button', {name: 'Refresh', exact: true}).click();
  const unavailableBody = await (await unavailable).json();
  await page.locator('[data-github-status]').filter({hasText: unavailableBody.error}).waitFor();
  check(await page.locator('[data-watch-id]').count() === 2 && await firstCard.getByRole('button', {name: 'Stop watch', exact: true}).isEnabled(), 'Saved watches and owner controls survive browse-provider failure');
  check(await page.locator('[data-github-watch-health]').getAttribute('data-state') === 'healthy', 'A later provider browse failure preserves freshly verified monitoring health');
  sql('UPDATE agent_github_watch_worker_v1 SET last_started_epoch=' + (Math.floor(Date.now() / 1000) - 900) + ',last_finished_epoch=' + (Math.floor(Date.now() / 1000) - 900));
  await page.getByRole('button', {name: 'Refresh', exact: true}).click();
  await page.locator('[data-github-watch-health][data-state=delayed]').waitFor();
  await page.locator('[data-github-workspace][aria-busy="false"]').waitFor();
  check(/Saved watch health remains available/.test(await page.locator('[data-github-status]').textContent()), 'Provider backoff does not hide a stopped or delayed worker');
  await page.setExtraHTTPHeaders({'X-Test-User': '3'});
  await page.reload(); await rendered();
  await page.setViewportSize({width: 390, height: 844});
  await page.waitForFunction(() => document.querySelector('#chatSidebar').getBoundingClientRect().right <= 0);
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Watch cards fit a phone viewport');
  check(await page.evaluate(() => {
    const content = document.querySelector('[data-github-workspace]');
    return content.scrollHeight > content.clientHeight && getComputedStyle(content).overflowY === 'auto' && [...content.querySelectorAll('*')].every(element => !(element.scrollHeight > element.clientHeight + 1 && ['auto', 'scroll'].includes(getComputedStyle(element).overflowY)));
  }), 'One content scroller contains the long watch and PR list');
  await page.screenshot({path: path.join(root, 'github-watches-mobile.png'), fullPage: true});
  await page.getByRole('button', {name: 'Open VP3 navigation', exact: true}).click();
  await page.waitForFunction(() => document.body.classList.contains('chat-nav-open') && document.querySelector('#chatSidebar').getBoundingClientRect().left >= -1);
  await page.getByRole('button', {name: 'Close menu', exact: true}).click();
  await page.waitForFunction(() => !document.body.classList.contains('chat-nav-open') && document.querySelector('#chatSidebar').getBoundingClientRect().right <= 0);
  check(await page.locator('[data-watch-id]').count() === 2, 'Mobile navigation opens and closes without covering or resetting watches');
  await page.setViewportSize({width: 1440, height: 950});
  await page.waitForFunction(() => document.querySelector('#chatSidebar').getBoundingClientRect().left >= -1);
  await page.screenshot({path: path.join(root, 'github-watches-desktop.png'), fullPage: true});

  // A current repository grant can explicitly resume a watch whose prior authority is stale.
  fixture('$policy=vp3_github_setting_v1($pdo,vp3_github_policy_key_v1(3));$policy["revision"]=str_repeat("d",32);vp3_github_save_setting_v1($pdo,vp3_github_policy_key_v1(3),$policy);');
  await page.getByRole('button', {name: 'Refresh', exact: true}).click(); await rendered();
  check(await firstCard.getByRole('button', {name: 'Resume watch', exact: true}).isEnabled(), 'Current authorized repository can resume a watch after a changed policy revision');
  await firstCard.getByRole('button', {name: 'Resume watch', exact: true}).click();
  await page.locator('[data-watch-id="' + watch.id + '"][data-watch-status="active"]').waitFor();
  check(!(await firstCard.textContent()).includes('Head aaaaa'), 'Resuming under changed authority clears the old observation');
  await rendered();

  // Disconnecting withdraws snapshots, while the owner can still stop the obsolete watch.
  sql("UPDATE agent_connections_v1 SET status='disconnected' WHERE owner_user_id=3");
  await page.getByRole('button', {name: 'Refresh', exact: true}).click();
  await page.getByText('Connect GitHub and choose repositories in Connections.', {exact: true}).waitFor();
  check(!/davemt74-lang\/software|Recover Chat loading/.test(await page.locator('[data-github-watches]').textContent()), 'Revoked connection clears private repository and PR snapshots');
  check(await page.locator('[data-github-cards] .pr-card').count() === 0, 'Revocation also clears the browse list');
  await firstCard.getByRole('button', {name: 'Stop watch', exact: true}).click();
  await page.locator('[data-watch-id="' + watch.id + '"][data-watch-status="stopped"]').waitFor();
  check((await call(200, {action: 'watches'})).monitoring.watches.some(item => item.id === watch.id && item.status === 'stopped'), 'Owner can stop a revoked watch without restoring provider access');
  await firstCard.getByRole('button', {name: 'Remove saved watch', exact: true}).click();
  await firstCard.waitFor({state: 'detached'});
  check((await call(200, {action: 'watches'})).monitoring.watches.length === 1, 'Stopped watches can be removed without needing a provider grant');

  // Another owner/session cannot keep the previous owner's cards visible.
  await page.setExtraHTTPHeaders({'X-Test-User': '1'});
  await page.getByRole('button', {name: 'Refresh', exact: true}).click();
  await page.locator('[data-github-status]').filter({hasText: 'account or session changed'}).waitFor();
  check(await page.locator('[data-watch-id]').count() === 0, 'Account switch clears all prior-owner watch details');
  await context.close();

  // Database Upgrade can be pending while the pre-existing GitHub browser remains usable.
  fixture('$pdo->exec("UPDATE agent_connections_v1 SET status=\'connected\' WHERE owner_user_id=3");');
  sql('DROP TABLE agent_github_watches_v1;DROP TABLE agent_github_watch_worker_v1');
  const upgrade = await browser.newPage({viewport: {width: 390, height: 844}, extraHTTPHeaders: {'X-Test-User': '3'}});
  await upgrade.goto(base + '/github-workspace.php');
  await upgrade.getByRole('tab', {name: 'Watches & pull requests', exact: true}).click();
  await upgrade.getByText('Current heads observed at', {exact: false}).waitFor({timeout: 30000});
  check(/Database Upgrade/.test(await upgrade.locator('[data-github-watch-help]').textContent()), 'Upgrade-needed message explains why watches are unavailable');
  check(await upgrade.locator('[data-github-cards] .pr-card').count() === 5 && await upgrade.getByRole('button', {name: 'Watch PR #1008', exact: true}).isDisabled(), 'Pending upgrade preserves browsing and disables unsupported writes');
  check(errors.length === 0, 'Watch journeys have no uncaught browser errors: ' + errors.join('; '));
  console.log('AGENT_GITHUB_WATCH_HTTP_BROWSER_V1=PASS (' + checks + ' cases)');
  console.log('Screenshots: ' + root);
} catch (error) {
  console.error(logs.slice(-7000)); throw error;
} finally {
  await browser?.close(); server?.kill();
}
